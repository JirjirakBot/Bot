<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Support\CustomServiceLimits;
use App\Support\Num;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «📏 محدودهٔ حجم و مدت» — the smallest and largest service a customer may build for themselves.
 *
 * Four numbers, each on its own button with its own cancelable prompt, each resettable to the
 * default on its own, and all four at once. Owner-only, like the price tiers it sits beside: this is
 * the other half of the same price list.
 */
class CustomLimitsScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $limits = CustomServiceLimits::forTenant($context->tenant);
        $kb = InlineKeyboardMarkup::make();
        foreach (CustomServiceLimits::LABELS as $field => $label) {
            $custom = CustomServiceLimits::isCustom($context->tenant, $field);
            $row = [InlineKeyboardButton::make(
                '✏️ '.$label.': '.CustomServiceLimits::figure($field, $limits[$field]),
                callback_data: "cslimset:{$field}",
            )];
            if ($custom) {
                $row[] = InlineKeyboardButton::make('🔄 پیش‌فرض', callback_data: "cslimreset:{$field}");
            }
            $kb->addRow(...$row);
        }
        $anyCustom = collect(array_keys(CustomServiceLimits::DEFAULTS))
            ->contains(fn (string $f) => CustomServiceLimits::isCustom($context->tenant, $f));
        if ($anyCustom) {
            $kb->addRow(InlineKeyboardButton::make('♻️ بازگشت همه به پیش‌فرض', callback_data: 'cslimresetall', style: Ui::DESTRUCTIVE));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:tiers'));

        $context->bot->editMessageText(
            text: Ui::screen('📏 محدودهٔ سرویس دلخواه',
                Ui::field('📊', 'حجم مجاز', CustomServiceLimits::gbRange($limits)),
                Ui::field('📅', 'مدت مجاز', CustomServiceLimits::daysRange($limits)),
                Ui::field('👥', 'تعداد کاربر مجاز', CustomServiceLimits::usersRange($limits)
                    .' (شامل قیمت: '.Num::persian((string) $limits['base_users']).')'),
                '',
                'مشتری فقط در همین محدوده می‌تواند حجم و مدت سرویس دلخواهش را انتخاب کند، و محدوده در همان پرسش به او نشان داده می‌شود.',
                'ℹ️ حجم نامحدود (۰) فقط وقتی مجاز است که «کمترین حجم» صفر باشد.',
                '',
                'ℹ️ تعداد کاربر فقط وقتی پرسیده می‌شود که «👥 تعداد کاربر هنگام خرید» روشن باشد و پنل سرور محدودیت کاربر را اجرا کند؛ هر کاربرِ بیش از «کاربرِ شاملِ قیمت» به‌اندازهٔ «قیمت هر کاربر اضافه» حساب می‌شود.',
                '',
                'پیش‌فرض: حجم ۰ تا ۱۰۰٬۰۰۰ گیگ · مدت ۱ تا ۳٬۶۵۰ روز · کاربر ۱ تا ۱۰ (۱ کاربر شامل قیمت).',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function askLimit(BotContext $context, string $field): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        if (! isset(CustomServiceLimits::LABELS[$field])) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $this->wizard->arm($context->user(), "cslimit:{$field}");
        [$lo, $hi] = CustomServiceLimits::BOUNDS[$field];
        $current = CustomServiceLimits::forTenant($context->tenant)[$field];
        $context->bot->editMessageText(
            text: '📏 '.CustomServiceLimits::LABELS[$field]."\n\n"
                .'الان: '.CustomServiceLimits::figure($field, $current)."\n"
                .'عدد جدید را بفرستید (بین '.CustomServiceLimits::figure($field, $lo).' و '.CustomServiceLimits::figure($field, $hi).'):'
                .(CustomServiceLimits::isGb($field) ? "\nکمتر از یک گیگ هم می‌شود، مثلاً ۰.۵." : '')
                .($field === 'min_gb' ? "\nℹ️ ۰ یعنی مشتری می‌تواند حجم نامحدود هم بسازد." : ''),
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter `cslimit` (KEYED): the field is the payload, the number is the answer. */
    public function save(BotContext $context, BotUser $admin, string $field, string $value): void
    {
        if (! $this->answeredByOwner($context, $admin, 'catalog')) {
            return;
        }
        if (! isset(CustomServiceLimits::LABELS[$field])) {
            $this->wizard->clear($admin);

            return;
        }

        // Gigabytes are read as a DECIMAL («۰٫۵» is half a gig) and days as a whole number. The digit
        // filter this used read «1.5» as FIFTEEN in both, which on a floor or a ceiling moves the
        // whole range by a factor of ten without a word.
        if (CustomServiceLimits::isGb($field)) {
            $number = Num::decimalOrNull((string) preg_replace('/\s*(گیگابایت|گیگ|gb|g)\s*$/iu', '', trim($value)));
            $problem = $number === null ? 'این یک عدد نیست. عدد صحیح یا اعشاری بفرستید، مثل ۲۰ یا ۰.۵.' : null;
        } elseif (Num::hasFraction($value)) {
            $number = null;
            $problem = CustomServiceLimits::dim($field) === 'users'
                ? 'تعداد کاربر عدد صحیح است (مثلاً ۲).'
                : 'مدت به روز کامل است؛ عدد صحیح بفرستید (مثلاً ۳۰).';
        } else {
            $number = Num::wholeOrNull($value);
            $problem = $number === null ? 'این یک عدد نیست. فقط رقم بفرستید.' : null;
        }
        $problem ??= CustomServiceLimits::problem($context->tenant, $field, $number);
        if ($problem !== null) {
            $this->wizard->arm($admin, "cslimit:{$field}");
            $context->bot->sendMessage(text: '❌ '.$problem, reply_markup: $this->cancelRow(false));

            return;
        }

        CustomServiceLimits::save($context->tenant, $field, $number);
        $this->wizard->clear($admin);
        AuditLog::record($context->tenant->id, 'custom_service.limit_changed', (int) $admin->telegram_id, null, [
            'field' => $field, 'value' => $number,
        ]);

        $limits = CustomServiceLimits::forTenant($context->tenant);
        $context->bot->sendMessage(
            text: '✅ '.CustomServiceLimits::LABELS[$field].' ذخیره شد.'."\n"
                .Ui::field('📊', 'حجم مجاز', CustomServiceLimits::gbRange($limits))."\n"
                .Ui::field('📅', 'مدت مجاز', CustomServiceLimits::daysRange($limits)),
            reply_markup: $this->backTo('cslimits'),
        );
    }

    public function reset(BotContext $context, string $field): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        if (! isset(CustomServiceLimits::LABELS[$field])) {
            $context->bot->answerCallbackQuery();

            return;
        }

        CustomServiceLimits::save($context->tenant, $field, null);
        AuditLog::record($context->tenant->id, 'custom_service.limit_changed', $context->telegramId(), null, [
            'field' => $field, 'value' => null,
        ]);
        $context->bot->answerCallbackQuery(text: CustomServiceLimits::LABELS[$field].' به پیش‌فرض برگشت.');
        $this->index($context);
    }

    /**
     * «♻️ بازگشت همه به پیش‌فرض» asks first: one tap on it threw away all four numbers, and the
     * button sits right under the per-field ones on a phone.
     */
    public function confirmResetAll(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $limits = CustomServiceLimits::forTenant($context->tenant);
        $context->bot->editMessageText(
            text: Ui::screen('♻️ بازگشت همه به پیش‌فرض',
                Ui::field('📊', 'حجم مجاز فعلی', CustomServiceLimits::gbRange($limits)),
                Ui::field('📅', 'مدت مجاز فعلی', CustomServiceLimits::daysRange($limits)),
                '',
                'همهٔ اعداد به پیش‌فرض برمی‌گردند: حجم ۰ تا ۱۰۰٬۰۰۰ گیگ · مدت ۱ تا ۳٬۶۵۰ روز · کاربر ۱ تا ۱۰. مطمئنید؟',
            ),
            reply_markup: InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('✅ بله، برگردان', callback_data: 'cslimresetallok', style: Ui::DESTRUCTIVE),
                InlineKeyboardButton::make('❌ نه', callback_data: 'cslimits'),
            ),
        );
        $context->bot->answerCallbackQuery();
    }

    public function resetAll(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        CustomServiceLimits::reset($context->tenant);
        AuditLog::record($context->tenant->id, 'custom_service.limits_reset', $context->telegramId(), null, []);
        $context->bot->answerCallbackQuery(text: 'همهٔ محدوده‌ها به پیش‌فرض برگشتند.');
        $this->index($context);
    }
}
