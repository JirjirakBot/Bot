<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AbandonedCheckout;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Tenant;
use App\Support\AbandonedCheckoutSettings;
use App\Support\AdminNav;
use App\Support\Num;
use App\Support\Pager;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Customers who got as far as an invoice and then stopped.
 *
 * The single highest-yield thing a shop can automate. These people chose a plan, saw a price and did
 * not pay — they are not leads, they are a checkout that stalled, and a nudge with the invoice link
 * still in it converts a share of them that no broadcast ever will.
 *
 * ── Stages, and why they are a list ─────────────────────────────────────────────────────────
 *
 * One reminder is a reminder; four is harassment. The stages are «after N hours, offer M% off», each
 * a row an admin adds and deletes, because the right ladder depends on the price: a shop selling
 * 50 000-toman plans nudges once and drops it, one selling annual plans chases for a week. A fixed
 * schedule would have been a guess baked into the code.
 *
 * `stopReminders` is the customer's side of the same feature and belongs in the same file: the button
 * on the nudge itself. Automated chasing without a way to stop it is what gets a bot reported.
 */
class AbandonedCartScreen extends BotScreen
{
    // ── Abandoned checkout recovery ─────────────────────────────────────

    /** Step 1 of the escalating-offer wizard: which reminder carries the discount. */
    public function addStage(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => 'abstagenum', 'abandon_wizard' => []])]);
        $context->bot->editMessageText(
            text: "🎟 تخفیف پلکانی (۱ از ۲)\n━━━━━━━━━━━━━━\n"
                ."این تخفیف روی چندمین یادآوری ارسال شود؟ عددی بین ۱ تا ۳ بفرستید.\n"
                .'(پیشنهاد: ۲ — یادآوری اول را ساده نگه دارید تا خریدار منتظر تخفیف نماند)',
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    public function saveStageHours(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $n = (int) preg_replace('/\D+/', '', Num::normalize($value));
        if ($n < 1 || $n > 3) {
            $this->reask($context, $admin, 'abstagenum', 'عدد نامعتبر است (۱ تا ۳). دوباره بفرستید:');

            return;
        }
        $wizard = array_merge($admin->meta['abandon_wizard'] ?? [], ['reminder' => $n]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['abandon_wizard' => $wizard])]);
        $this->ask(
            $context, $admin->fresh() ?? $admin, 'abstagepct', "🎟 تخفیف پلکانی\nدرصد تخفیف را بفرستید (۱ تا ۱۰۰):", 2, 2);
    }

    public function saveStagePercent(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $percent = (int) preg_replace('/\D+/', '', Num::normalize($value));
        if ($percent < 1 || $percent > 100) {
            $this->reask($context, $admin, 'abstagepct', 'درصد نامعتبر است (۱ تا ۱۰۰). دوباره بفرستید:');

            return;
        }
        $wizard = $admin->meta['abandon_wizard'] ?? [];
        if (! isset($wizard['reminder'])) {
            $context->bot->sendMessage(
                text: "اطلاعات این پلهٔ یادآوری کامل نیست، پس ذخیره نشد.\n"
                    .'دوباره از ابتدا بسازید و مراحل را پشت‌هم کامل کنید.',
                reply_markup: $this->backTo('admin:abandoned'),
            );

            return;
        }

        $stages = AbandonedCheckoutSettings::forTenant($context->tenant)['stages'];
        $stages[] = ['reminder' => (int) $wizard['reminder'], 'percent' => $percent];
        AbandonedCheckoutSettings::save($context->tenant, ['stages' => $stages]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['abandon_wizard' => null])]);

        // A stage is useless if the reminder that carries it never fires.
        $settings = AbandonedCheckoutSettings::forTenant($context->tenant->fresh());
        $warn = (int) $wizard['reminder'] > $settings['max_reminders']
            ? "\n\n⚠️ تعداد یادآوری‌ها {$settings['max_reminders']} است، پس این مرحله فعلاً ارسال نمی‌شود. «🔁 دفعات» را افزایش دهید."
            : '';

        $context->bot->sendMessage(
            text: '✅ تخفیف پلکانی اضافه شد.'.$warn,
            reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:abandoned')),
        );
    }

    /**
     * Confirm before removing a reminder rung.
     *
     * The ladder is the feature: each rung is a reminder at a delay with a discount, and pulling one
     * out silently changes what every abandoned basket from now on receives. It sits in a list row a
     * mis-tap from its neighbour, and nothing afterwards says a rung went missing.
     */
    public function confirmDeleteStage(BotContext $context, int $index): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        $stages = AbandonedCheckoutSettings::forTenant($context->tenant)['stages'];
        if (! isset($stages[$index])) {
            $context->bot->answerCallbackQuery(text: 'این پلهٔ یادآوری پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
            $this->carts($context);

            return;
        }
        $stage = $stages[$index];

        $context->bot->editMessageText(
            text: "⚠️ حذف پلهٔ یادآوری\n━━━━━━━━━━━━━━\n"
                ."یادآوری {$stage['reminder']} با {$stage['percent']}٪ تخفیف حذف می‌شود.\n\n"
                .'از این پس سبدهای رهاشده این پله را دریافت نمی‌کنند. مطمئنید؟',
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "abstagedel:{$index}"))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'admin:abandoned')),
        );
        $context->bot->answerCallbackQuery();
    }

    public function deleteStage(BotContext $context, int $index): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        $stages = AbandonedCheckoutSettings::forTenant($context->tenant)['stages'];
        if (! isset($stages[$index])) {
            $context->bot->answerCallbackQuery(text: 'این پلهٔ یادآوری پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        unset($stages[$index]);
        AbandonedCheckoutSettings::save($context->tenant, ['stages' => array_values($stages)]);
        $context->bot->answerCallbackQuery(text: 'حذف شد.');
        $this->carts($context);
    }

    public function carts(BotContext $context, int $page = 0): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }

        $settings = AbandonedCheckoutSettings::forTenant($context->tenant);
        $open = AbandonedCheckout::where('tenant_id', $context->tenant->id)->whereNull('recovered_at')->whereNull('dismissed_at')->count();
        $recovered = AbandonedCheckout::where('tenant_id', $context->tenant->id)->whereNotNull('recovered_at')->count();
        $recentTotal = AbandonedCheckout::where('tenant_id', $context->tenant->id)->count();
        $page = Pager::clamp($page, $recentTotal);
        $recent = AbandonedCheckout::where('tenant_id', $context->tenant->id)->with(['order', 'botUser'])->latest('id')
            ->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(
                $settings['enabled'] ? '🟢 یادآوری روشن' : '🔴 یادآوری خاموش',
                callback_data: 'abandoned:toggle',
                style: $settings['enabled'] ? Ui::CONFIRM : Ui::DESTRUCTIVE,
            ))
            ->addRow(
                InlineKeyboardButton::make('⏱ تأخیر: '.$settings['delay_minutes'].' دقیقه', callback_data: 'abandonset:delay'),
                InlineKeyboardButton::make('🔁 دفعات: '.$settings['max_reminders'], callback_data: 'abandonset:max'),
            )
            ->addRow(InlineKeyboardButton::make('✏️ متن یادآوری', callback_data: 'abandonset:message'))
            ->addRow(
                InlineKeyboardButton::make('➕ افزودن تخفیف پلکانی', callback_data: 'abstageadd'),
                InlineKeyboardButton::make('⏳ اعتبار کد: '.$settings['code_ttl_days'].' روز', callback_data: 'abandonset:ttl'),
            );
        // The escalating incentives, each deletable in place.
        foreach ($settings['stages'] as $i => $stage) {
            $kb->addRow(InlineKeyboardButton::make(
                "🗑 یادآوری {$stage['reminder']} → {$stage['percent']}٪ تخفیف",
                callback_data: "abstagedelask:{$i}",
            ));
        }
        foreach ($recent as $item) {
            $state = $item->recovered_at ? '✅' : ($item->dismissed_at ? '⚪️' : '🟠');
            $name = trim((string) ($item->botUser?->first_name ?? '')) ?: (string) $item->botUser?->telegram_id;
            $kb->addRow(InlineKeyboardButton::make("{$state} {$name} · سفارش #{$item->order_id}", callback_data: "abandon:{$item->id}"));
        }
        Pager::addNav($kb, $recentTotal, $page, fn (int $pg) => "abpage:{$pg}");
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:growth'));

        $context->bot->editMessageText(
            text: "🛒 بازیابی خرید نیمه‌کاره\n━━━━━━━━━━━━━━\n"
                .'📄 '.Pager::label($recentTotal, $page)."\n"
                ."پس از {$settings['delay_minutes']} دقیقه، سفارش‌های خرید پرداخت‌نشده حداکثر {$settings['max_reminders']} بار یادآوری می‌شوند.\n\n"
                ."🟠 باز: {$open}\n✅ بازیابی‌شده: {$recovered}\n\n"
                // What the stages below ACTUALLY do, rather than the shape they usually have: the
                // wizard accepts a stage on reminder 1 too, and «یادآوری اول ساده می‌ماند» was then
                // a promise the shop was not keeping.
                .(empty($settings['stages'])
                    ? "بدون تخفیف پلکانی — با «➕ افزودن تخفیف پلکانی» می‌توانید روی یادآوری‌ها کد تخفیف بگذارید.\n\n"
                    : "🎟 تخفیف پلکانی فعال است: هر یادآوری همان درصدِ ردیف خودش را می‌فرستد (و تا ردیف بعدی، همان ادامه پیدا می‌کند). کد یک‌بارمصرف است.\n\n")
                .'هر کاربر در هر نوبت فقط بابت جدیدترین سفارش ناقص خود پیام می‌گیرد.',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function toggle(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        $settings = AbandonedCheckoutSettings::forTenant($context->tenant);
        AbandonedCheckoutSettings::save($context->tenant, ['enabled' => ! $settings['enabled']]);
        AuditLog::record($context->tenant->id, 'abandoned_checkout.toggled', (int) $context->bot->userId(), $context->tenant, ['enabled' => ! $settings['enabled']]);
        $this->carts($context);
    }

    public function askSetting(BotContext $context, string $key): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        if (! in_array($key, ['delay', 'max', 'message', 'ttl'], true)) {
            $context->bot->answerCallbackQuery(text: 'این دکمه از یک پیام قدیمی است و دیگر کار نمی‌کند. از منو، صفحه را دوباره باز کنید.', show_alert: true);

            return;
        }
        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => "abandonsetting:{$key}"])]);
        $prompt = match ($key) {
            'delay' => 'تأخیر ارسال را به دقیقه بفرستید (بین ۱۵ تا ۱۰٬۰۸۰):',
            'max' => 'حداکثر تعداد یادآوری را بفرستید (۱ تا ۳):',
            'ttl' => 'اعتبار کد تخفیف پلکانی را به روز بفرستید (۱ تا ۳۰):',
            default => 'متن یادآوری خرید نیمه‌کاره را بفرستید:',
        };
        $context->bot->editMessageText(text: "🛒 تنظیم بازیابی خرید\n━━━━━━━━━━━━━━\n{$prompt}", reply_markup: $this->cancelRow(false));
        $context->bot->answerCallbackQuery();
    }

    public function saveSetting(BotContext $context, BotUser $admin, string $key, string $value): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id) || ! in_array($key, ['delay', 'max', 'message', 'ttl'], true)) {
            return;
        }
        if ($key === 'message') {
            $value = trim($value);
            if ($value === '') {
                $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => 'abandonsetting:message'])]);
                $context->bot->sendMessage(text: 'متن خالی است. دوباره بفرستید:', reply_markup: $this->cancelRow(false));

                return;
            }
            AbandonedCheckoutSettings::save($context->tenant, ['message' => mb_substr($value, 0, 800)]);
        } else {
            $number = (int) preg_replace('/\D+/', '', Num::normalize($value));
            $valid = match ($key) {
                'delay' => $number >= 15 && $number <= 10080,
                'ttl' => $number >= 1 && $number <= 30,
                default => $number >= 1 && $number <= 3,
            };
            if (! $valid) {
                $this->wizard->arm($admin, "abandonsetting:{$key}");
                $context->bot->sendMessage(text: 'مقدار خارج از محدوده است. دوباره بفرستید:', reply_markup: $this->stepKeyboard($admin));

                return;
            }
            AbandonedCheckoutSettings::save($context->tenant, [match ($key) {
                'delay' => 'delay_minutes',
                'ttl' => 'code_ttl_days',
                default => 'max_reminders',
            } => $number]);
        }

        $context->bot->sendMessage(text: '✅ تنظیمات ذخیره شد.', reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:abandoned')));
    }

    public function detail(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        $item = AbandonedCheckout::where('tenant_id', $context->tenant->id)->with(['order', 'botUser'])->find($id);
        if (! $item) {
            $context->bot->answerCallbackQuery(text: 'این پلهٔ یادآوری پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $state = $item->recovered_at ? '✅ بازیابی‌شده' : ($item->dismissed_at ? '⚪️ متوقف‌شده' : '🟠 باز');
        $kb = InlineKeyboardMarkup::make();
        if (! $item->recovered_at && ! $item->dismissed_at) {
            $kb->addRow(InlineKeyboardButton::make('⏹ توقف یادآوری', callback_data: "abandondismiss:{$id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🗑 پاک‌کردن سابقه', callback_data: "abdelask:{$id}", style: Ui::DESTRUCTIVE));
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:abandoned'));
        $context->bot->editMessageText(
            text: "🛒 خرید نیمه‌کاره #{$item->order_id}\n━━━━━━━━━━━━━━\n"
                .'کاربر: '.($item->botUser?->first_name ?: $item->botUser?->telegram_id)."\n"
                .'مبلغ: '.number_format((int) $item->order?->amount)." تومان\n"
                ."یادآوری‌های ارسال‌شده: {$item->reminders_sent}\nوضعیت: {$state}",
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** «⏹ توقف یادآوری» — no more reminders for this cart. */
    public static function dismissCart(Tenant $tenant, int $id): int
    {
        return AbandonedCheckout::where('tenant_id', $tenant->id)->whereKey($id)->update(['dismissed_at' => now()]);
    }

    /** «🗑 پاک‌کردن سابقه» — the record goes; a cart that still qualifies may be found again. */
    public static function deleteCart(Tenant $tenant, int $id): int
    {
        return AbandonedCheckout::where('tenant_id', $tenant->id)->whereKey($id)->delete();
    }

    public function dismiss(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        self::dismissCart($context->tenant, $id);
        $context->bot->answerCallbackQuery(text: 'یادآوری متوقف شد.');
        $this->detail($context, $id);
    }

    public function confirmDelete(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        if (! AbandonedCheckout::where('tenant_id', $context->tenant->id)->whereKey($id)->exists()) {
            $context->bot->answerCallbackQuery(text: 'این پلهٔ یادآوری پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✅ بله، پاک شود', callback_data: "abdel:{$id}", style: Ui::DESTRUCTIVE))
            ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "abandon:{$id}"));
        $context->bot->editMessageText(text: '⚠️ سابقه این خرید نیمه‌کاره پاک شود؟ در صورت واجد شرایط بودن ممکن است دوباره شناسایی شود.', reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        self::deleteCart($context->tenant, $id);
        $context->bot->answerCallbackQuery(text: 'سابقه پاک شد.');
        $this->carts($context);
    }

    public function stopReminders(BotContext $context, int $orderId): void
    {
        $user = $context->user();
        $order = Order::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)->find($orderId);
        if (! $order) {
            $context->bot->answerCallbackQuery(text: 'سفارش یافت نشد.', show_alert: true);

            return;
        }
        AbandonedCheckout::updateOrCreate(
            ['order_id' => $order->id],
            ['tenant_id' => $context->tenant->id, 'bot_user_id' => $user->id, 'dismissed_at' => now()],
        );
        AbandonedCheckout::where('order_id', $order->id)->update(['dismissed_at' => now()]);
        $context->bot->answerCallbackQuery(text: 'یادآوری این خرید متوقف شد ✅', show_alert: true);
    }
}
