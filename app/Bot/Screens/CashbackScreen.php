<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\PaymentCashbackRedemption;
use App\Models\PaymentCashbackRule;
use App\Services\PaymentCashbackService;
use App\Support\Num;
use App\Support\Ui;
use Illuminate\Support\Carbon;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Paying customers back a slice of what they spent, to steer them onto a cheaper rail.
 *
 * The point is not generosity. Card-to-card costs a seller manual review and a bank's patience;
 * wallet top-ups cost nothing and settle instantly. «5% back on wallet top-ups over 200 000» moves
 * customers to the rail the shop wants, and pays for itself in the reviews it stops needing.
 *
 * ── A cap, always ───────────────────────────────────────────────────────────────────────────
 *
 * Every rule carries a ceiling per payment, because a percentage without one is an open cheque: one
 * customer topping up ten million toman collects the whole promotion. The cap is asked for as a step
 * of the wizard rather than left optional, so a rule cannot be created without one by accident.
 */
class CashbackScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }

        $rules = PaymentCashbackRule::where('tenant_id', $context->tenant->id)->orderBy('rail')->orderBy('min_amount')->get();
        $paid = PaymentCashbackRedemption::where('tenant_id', $context->tenant->id)->sum('reward_amount');
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('➕ قانون کش‌بک جدید', callback_data: 'cbnew', style: Ui::CONFIRM));
        foreach ($rules as $rule) {
            $reward = $rule->reward_type === 'percent'
                ? rtrim(rtrim((string) $rule->reward_value, '0'), '.').'٪'
                : number_format((int) $rule->reward_value).' ت';
            $kb->addRow(InlineKeyboardButton::make(
                ($rule->is_active ? '🟢 ' : '🔴 ').$rule->name.' · '.$reward.' · '.$this->scopeBadge($rule->applies_to),
                callback_data: "cb:{$rule->id}",
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:payrules'));

        $context->bot->editMessageText(
            text: "🎁 کش‌بک\n━━━━━━━━━━━━━━\n"
                ."برای هر روش پرداخت چند پلهٔ مبلغی بسازید؛ برای هر پرداخت، دقیق‌ترین روش و بالاترین پلهٔ واجد شرایط اعمال می‌شود.\n\n"
                ."هر قانون می‌تواند روی «شارژ کیف پول»، «خرید سرویس» یا هر دو اعمال شود — از صفحهٔ خود قانون تغییرش دهید.\n\n"
                .'📋 قوانین: '.$rules->count()."\n💰 مجموع کش‌بک پرداخت‌شده: ".number_format((int) $paid).' تومان',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function create(BotContext $context, ?int $editId = null): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }

        $wizard = [];
        if ($editId) {
            $rule = PaymentCashbackRule::where('tenant_id', $context->tenant->id)->find($editId);
            if (! $rule) {
                $context->bot->answerCallbackQuery(text: 'قانون یافت نشد.', show_alert: true);

                return;
            }
            $wizard = [
                'edit_id' => $rule->id, 'name' => $rule->name, 'rail' => $rule->rail,
                'min_amount' => (int) $rule->min_amount, 'reward_type' => $rule->reward_type,
                'reward_value' => (float) $rule->reward_value, 'max_reward' => $rule->max_reward,
                'starts_at' => $rule->starts_at?->format('Y-m-d H:i'),
                'ends_at' => $rule->ends_at?->format('Y-m-d H:i'),
            ];
        }

        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'cashback_wizard' => $wizard, 'step_trail' => [],
        ])]);
        $current = isset($wizard['name']) ? "\nمقدار فعلی: {$wizard['name']}" : '';
        $this->ask(
            $context,
            $admin->fresh() ?? $admin,
            'cbname',
            "🎁 قانون کش‌بک\n━━━━━━━━━━━━━━\nیک نام مدیریتی کوتاه بفرستید؛ مثلاً «۱۰٪ شارژ میلیونی».{$current}",
            1,
            8,
            edit: true,
        );
    }

    public function saveName(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->admin($context, $admin)) {
            return;
        }
        $value = trim($value);
        if (mb_strlen($value) < 2 || mb_strlen($value) > 80) {
            $this->reprompt($context, $admin, 'cbname', 'نام باید بین ۲ تا ۸۰ نویسه باشد. دوباره بفرستید:');

            return;
        }
        $this->put($admin, ['name' => $value], null);
        // Drawn FROM the rail list the rule engine accepts, rather than beside it. The two were
        // written out separately and drifted the moment a rail was added: a rail accepted by
        // pickRail() with no button anywhere could only be used by knowing the callback data. A wizard step that offers fewer choices than the step
        // behind it accepts is a feature that looks finished and is not.
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🌐 همه روش‌ها', callback_data: 'cbrail:all'));

        $row = [];
        foreach (PaymentCashbackService::RAILS as $rail) {
            if ($rail === 'all') {
                continue;   // full width, already drawn above
            }
            $row[] = InlineKeyboardButton::make($this->railButton($rail), callback_data: "cbrail:{$rail}");
            if (count($row) === 2) {
                $kb->addRow(...$row);
                $row = [];
            }
        }
        if ($row) {
            $kb->addRow(...$row);
        }

        $kb->addRow(
            InlineKeyboardButton::make('◀️ مرحله قبل', callback_data: 'wizback'),
            InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel'),
        );
        $context->bot->sendMessage(text: "🎁 قانون کش‌بک (۲ از ۸)\nروش پرداخت مشمول را انتخاب کنید:", reply_markup: $kb);
    }

    public function pickRail(BotContext $context, string $rail): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        if (! in_array($rail, PaymentCashbackService::RAILS, true)) {
            $context->bot->answerCallbackQuery(text: 'روش نامعتبر است.', show_alert: true);

            return;
        }
        $admin = $context->user();
        if (empty($admin->meta['cashback_wizard']['name'])) {
            $context->bot->answerCallbackQuery(text: 'فرایند منقضی شده؛ دوباره شروع کنید.', show_alert: true);

            return;
        }
        $this->put($admin, ['rail' => $rail], null);
        $this->ask(
            $context,
            $admin->fresh() ?? $admin,
            'cbmin',
            '🎁 قانون کش‌بک'."\n".'حداقل مبلغ شارژ را به تومان بفرستید؛ مثلاً 1000000:',
            3,
            8,
            edit: true,
        );
    }

    public function saveMinimum(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->admin($context, $admin)) {
            return;
        }
        $amount = $this->integer($value);
        if ($amount < 0 || $amount > 5000000000) {
            $this->reprompt($context, $admin, 'cbmin', 'مبلغ نامعتبر است. یک عدد بین ۰ تا ۵ میلیارد تومان بفرستید:');

            return;
        }
        $this->put($admin, ['min_amount' => $amount], null);
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('٪ درصدی', callback_data: 'cbtype:percent'), InlineKeyboardButton::make('💵 مبلغ ثابت', callback_data: 'cbtype:fixed'))
            ->addRow(
                InlineKeyboardButton::make('◀️ مرحله قبل', callback_data: 'wizback'),
                InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel'),
            );
        $context->bot->sendMessage(text: "🎁 قانون کش‌بک (۴ از ۸)\nنوع پاداش را انتخاب کنید:", reply_markup: $kb);
    }

    public function pickType(BotContext $context, string $type): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        if (! in_array($type, ['percent', 'fixed'], true)) {
            $context->bot->answerCallbackQuery(text: 'نوع نامعتبر است.', show_alert: true);

            return;
        }
        $admin = $context->user();
        if (empty($admin->meta['cashback_wizard']['rail'])) {
            $context->bot->answerCallbackQuery(text: 'فرایند منقضی شده؛ دوباره شروع کنید.', show_alert: true);

            return;
        }
        $this->put($admin, ['reward_type' => $type], null);
        $hint = $type === 'percent' ? 'درصد را بفرستید؛ مثلاً 10 یا 7.5:' : 'مبلغ ثابت پاداش را به تومان بفرستید:';
        $this->ask(
            $context, $admin->fresh() ?? $admin, 'cbvalue', "🎁 قانون کش‌بک\n{$hint}", 5, 8, edit: true);
    }

    public function saveValue(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->admin($context, $admin)) {
            return;
        }
        $wizard = $admin->meta['cashback_wizard'] ?? [];
        $normalized = str_replace(',', '.', Num::normalize(trim($value)));
        $number = is_numeric($normalized) ? (float) $normalized : -1;
        $valid = ($wizard['reward_type'] ?? null) === 'percent'
            ? $number > 0 && $number <= 100
            : $number > 0 && $number <= 5000000000;
        if (! $valid) {
            $this->reprompt($context, $admin, 'cbvalue', 'مقدار نامعتبر است؛ درصد باید حداکثر ۱۰۰ و مبلغ ثابت باید مثبت باشد:');

            return;
        }
        $this->put($admin, ['reward_value' => $number], null);
        $this->ask(
            $context,
            $admin->fresh() ?? $admin,
            'cbcap',
            '🎁 قانون کش‌بک'."\n".'سقف پاداش هر تراکنش را به تومان بفرستید؛ 0 یعنی بدون سقف:',
            6,
            8,
        );
    }

    public function saveCap(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->admin($context, $admin)) {
            return;
        }
        $cap = $this->integer($value);
        if ($cap < 0 || $cap > 5000000000) {
            $this->reprompt($context, $admin, 'cbcap', 'سقف نامعتبر است. عدد مثبت یا 0 بفرستید:');

            return;
        }
        $this->put($admin, ['max_reward' => $cap > 0 ? $cap : null], null);
        $this->ask(
            $context,
            $admin->fresh() ?? $admin,
            'cbstart',
            '🎁 قانون کش‌بک'."\n".'زمان شروع را با قالب 2026-08-01 09:30 بفرستید؛ برای شروع فوری «-» بفرستید:',
            7,
            8,
        );
    }

    public function saveStart(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->admin($context, $admin)) {
            return;
        }
        $date = trim($value) === '-' ? null : $this->date($value);
        if (trim($value) !== '-' && ! $date) {
            $this->reprompt($context, $admin, 'cbstart', 'تاریخ نامعتبر است. نمونه: 2026-08-01 09:30 یا -');

            return;
        }
        $this->put($admin, ['starts_at' => $date?->format('Y-m-d H:i:s')], null);
        $this->ask(
            $context,
            $admin->fresh() ?? $admin,
            'cbend',
            '🎁 قانون کش‌بک'."\n".'زمان پایان را با همان قالب بفرستید؛ برای بدون انقضا «-» بفرستید:',
            8,
            8,
        );
    }

    public function saveEnd(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->admin($context, $admin)) {
            return;
        }
        $date = trim($value) === '-' ? null : $this->date($value);
        $wizard = $admin->meta['cashback_wizard'] ?? [];
        $start = ! empty($wizard['starts_at']) ? Carbon::parse($wizard['starts_at']) : null;
        if ((trim($value) !== '-' && ! $date) || ($date && $start && $date->lte($start))) {
            $this->reprompt($context, $admin, 'cbend', 'پایان باید معتبر و بعد از زمان شروع باشد؛ یا «-» بفرستید:');

            return;
        }

        $attributes = [
            'name' => $wizard['name'] ?? null, 'rail' => $wizard['rail'] ?? null,
            'min_amount' => $wizard['min_amount'] ?? null, 'reward_type' => $wizard['reward_type'] ?? null,
            'reward_value' => $wizard['reward_value'] ?? null, 'max_reward' => $wizard['max_reward'] ?? null,
            'starts_at' => $wizard['starts_at'] ?? null, 'ends_at' => $date?->format('Y-m-d H:i:s'),
        ];
        if (in_array(null, array_intersect_key($attributes, array_flip(['name', 'rail', 'min_amount', 'reward_type', 'reward_value'])), true)) {
            $context->bot->sendMessage(text: 'اطلاعات ناقص است؛ قانون را دوباره بسازید.', reply_markup: $this->backTo('admin:cashback'));

            return;
        }

        $rule = ! empty($wizard['edit_id'])
            ? PaymentCashbackRule::where('tenant_id', $context->tenant->id)->find($wizard['edit_id'])
            : new PaymentCashbackRule(['tenant_id' => $context->tenant->id, 'is_active' => true]);
        if (! $rule) {
            $context->bot->sendMessage(text: 'قانون یافت نشد.', reply_markup: $this->backTo('admin:cashback'));

            return;
        }
        $rule->fill($attributes)->save();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['cashback_wizard' => null, 'awaiting' => null])]);
        AuditLog::record($context->tenant->id, 'payment_cashback.saved', (int) $admin->telegram_id, $rule);
        $context->bot->sendMessage(text: '✅ قانون کش‌بک ذخیره شد.', reply_markup: $this->backTo('admin:cashback'));
    }

    public function detail(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $rule = PaymentCashbackRule::where('tenant_id', $context->tenant->id)->find($id);
        if (! $rule) {
            $context->bot->answerCallbackQuery(text: 'قانون یافت نشد.', show_alert: true);

            return;
        }
        $count = $rule->redemptions()->count();
        $paid = $rule->redemptions()->sum('reward_amount');
        $reward = $rule->reward_type === 'percent'
            ? rtrim(rtrim((string) $rule->reward_value, '0'), '.').'٪'
            : number_format((int) $rule->reward_value).' تومان';
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✏️ ویرایش کامل', callback_data: "cbedit:{$id}"))
            ->addRow(InlineKeyboardButton::make('🔁 شامل: '.$this->scopeLabel($rule->applies_to), callback_data: "cbscope:{$id}"))
            ->addRow(InlineKeyboardButton::make($rule->is_active ? '🔴 غیرفعال‌کردن' : '🟢 فعال‌کردن', callback_data: "cbtoggle:{$id}"))
            ->addRow(InlineKeyboardButton::make('🗑 حذف قانون', callback_data: "cbdelask:{$id}", style: Ui::DESTRUCTIVE))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:cashback'));
        $context->bot->editMessageText(
            text: "🎁 {$rule->name}\n━━━━━━━━━━━━━━\n"
                .'وضعیت: '.$this->status($rule)."\nروش: ".$this->railLabel($rule->rail)."\n"
                .'شامل: '.$this->scopeLabel($rule->applies_to)."\n"
                .'حداقل مبلغ: '.number_format((int) $rule->min_amount)." تومان\nپاداش: {$reward}\n"
                .'سقف پاداش: '.($rule->max_reward ? number_format((int) $rule->max_reward).' تومان' : 'بدون سقف')."\n"
                .'شروع: '.($rule->starts_at?->format('Y-m-d H:i') ?? 'فوری')."\nپایان: ".($rule->ends_at?->format('Y-m-d H:i') ?? 'بدون انقضا')."\n\n"
                .'دفعات استفاده: '.number_format($count)."\nمجموع پرداخت: ".number_format((int) $paid).' تومان',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * Cycle what a rule covers: both → top-up only → purchase only → both.
     *
     * A cycle rather than a picker screen because there are three values and the label already says
     * which one is current — the same shape the panel renew-mode and reseller-tier buttons use.
     *
     * Rules that predate this all read «فقط شارژ کیف پول», which is what they were authored to mean.
     * Widening one to cover sales is a deliberate tap here, never something a deploy did to a shop's
     * money on its behalf.
     */
    public function cycleScope(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $rule = PaymentCashbackRule::where('tenant_id', $context->tenant->id)->find($id);
        if (! $rule) {
            $context->bot->answerCallbackQuery(text: 'قانون یافت نشد.', show_alert: true);

            return;
        }

        $next = match ($rule->applies_to) {
            'both' => PaymentCashbackService::TOPUP,
            PaymentCashbackService::TOPUP => PaymentCashbackService::PURCHASE,
            default => 'both',
        };
        $rule->update(['applies_to' => $next]);
        AuditLog::record($context->tenant->id, 'payment_cashback.scope', (int) $context->bot->userId(), $rule, ['applies_to' => $next]);

        $context->bot->answerCallbackQuery(text: 'شامل: '.$this->scopeLabel($next));
        $this->detail($context, $id);
    }

    private function scopeLabel(?string $scope): string
    {
        return PaymentCashbackService::SCOPES[$scope ?? 'both'] ?? PaymentCashbackService::SCOPES['both'];
    }

    /** The short form for a list row, where the full sentence would not fit beside the reward. */
    private function scopeBadge(?string $scope): string
    {
        return match ($scope) {
            PaymentCashbackService::TOPUP => '👛 شارژ',
            PaymentCashbackService::PURCHASE => '🛒 خرید',
            default => '👛🛒 هر دو',
        };
    }

    public function toggle(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $rule = PaymentCashbackRule::where('tenant_id', $context->tenant->id)->find($id);
        if (! $rule) {
            $context->bot->answerCallbackQuery(text: 'قانون یافت نشد.', show_alert: true);

            return;
        }
        $rule->update(['is_active' => ! $rule->is_active]);
        AuditLog::record($context->tenant->id, 'payment_cashback.toggled', (int) $context->bot->userId(), $rule, ['is_active' => $rule->is_active]);
        $context->bot->answerCallbackQuery(text: $rule->is_active ? 'فعال شد ✅' : 'غیرفعال شد.');
        $this->detail($context, $id);
    }

    public function confirmDelete(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        if (! PaymentCashbackRule::where('tenant_id', $context->tenant->id)->whereKey($id)->exists()) {
            $context->bot->answerCallbackQuery(text: 'این قانون پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "cbdel:{$id}", style: Ui::DESTRUCTIVE))
            ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "cb:{$id}"));
        $context->bot->editMessageText(text: '⚠️ قانون حذف شود؟ سوابق کش‌بک‌های قبلی برای گزارش مالی حفظ می‌شوند.', reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $rule = PaymentCashbackRule::where('tenant_id', $context->tenant->id)->find($id);
        if ($rule) {
            AuditLog::record($context->tenant->id, 'payment_cashback.deleted', (int) $context->bot->userId(), $rule, ['name' => $rule->name]);
            $rule->delete();
        }
        $context->bot->answerCallbackQuery(text: 'قانون حذف شد.');
        $this->index($context);
    }

    private function put(BotUser $admin, array $values, ?string $awaiting): void
    {
        $admin->refresh();
        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'awaiting' => $awaiting,
            'cashback_wizard' => array_merge($admin->meta['cashback_wizard'] ?? [], $values),
        ])]);
    }

    /**
     * Re-ask the step the admin is standing in after rejecting what they sent.
     *
     * Keeps the step's own controls — including «◀️ مرحله قبل» — so a value this wizard refuses does
     * not quietly cost the admin their way back through eight steps.
     */
    private function reprompt(BotContext $context, BotUser $admin, string $awaiting, string $text): void
    {
        $this->put($admin, [], $awaiting);
        $context->bot->sendMessage(text: $text, reply_markup: $this->stepKeyboard($admin->fresh() ?? $admin));
    }

    public function admin(BotContext $context, BotUser $admin): bool
    {
        return $context->tenant->type !== 'reseller' && $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id);
    }

    private function integer(string $value): int
    {
        $normalized = str_replace([',', '٬', ' '], '', Num::normalize(trim($value)));

        return ctype_digit($normalized) ? (int) $normalized : -1;
    }

    private function date(string $value): ?Carbon
    {
        try {
            $date = Carbon::createFromFormat('!Y-m-d H:i', Num::normalize(trim($value)), config('app.timezone'));

            return $date && $date->format('Y-m-d H:i') === Num::normalize(trim($value)) ? $date : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The same rail, as a button.
     *
     * Separate from railLabel() because that one is read inside a sentence («روش: کارت‌به‌کارت»)
     * where an emoji is noise, and this one is read as a target on a phone where it is the fastest
     * thing to aim at. An unknown rail still gets a button — a missing label is a cosmetic problem,
     * a missing option is a missing feature.
     */
    private function railButton(string $rail): string
    {
        $emoji = match ($rail) {
            'card' => '💳', 'gateway' => '🏦', 'customgw' => '🏧',
            'crypto', 'nowpay', 'plisio' => '🪙',
            'hooshpay', 'tonpays', 'variza', 'cubepay', 'iranpay', 'abangateway' => '🏦',
            'cubecrypto' => '🪙',
            default => '•',
        };

        return $emoji.' '.$this->railLabel($rail);
    }

    private function railLabel(string $rail): string
    {
        return match ($rail) {
            'all' => 'همه روش‌های پرداخت', 'card' => 'کارت‌به‌کارت', 'gateway' => 'درگاه پرداخت',
            'customgw' => 'درگاه سفارشی', 'crypto' => 'Cryptomus', 'nowpay' => 'NowPayments',
            'plisio' => 'Plisio', 'hooshpay' => 'هوش‌پی', 'tonpays' => 'تون‌پی',
            'variza' => 'واریزا', 'cubepay' => 'کیوب‌پی', 'iranpay' => 'ایران‌پی', 'abangateway' => 'آبان‌گیت‌وی',
            'cubecrypto' => 'کیوب‌پی (ارز دیجیتال)',
            default => $rail,
        };
    }

    private function status(PaymentCashbackRule $rule): string
    {
        return match (true) {
            ! $rule->is_active => '🔴 غیرفعال',
            $rule->ends_at?->isPast() => '⚪️ پایان‌یافته',
            $rule->starts_at?->isFuture() => '🟡 زمان‌بندی‌شده',
            default => '🟢 فعال',
        };
    }
}
