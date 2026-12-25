<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Payment;
use App\Models\PaymentCashbackRedemption;
use App\Models\PaymentCashbackRule;
use App\Services\PaymentCashbackService;
use App\Support\AdminFormat;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\PaymentRails;
use App\Support\Ui;
use Illuminate\Support\Carbon;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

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
 * of the wizard rather than left on the card, so a rule is never created without one by accident.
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
        $kb = new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton('➕ قانون کش‌بک جدید', callback_data: 'cbnew', style: Ui::CONFIRM));
        foreach ($rules as $rule) {
            $reward = $rule->reward_type === 'percent'
                ? rtrim(rtrim((string) $rule->reward_value, '0'), '.').'٪'
                : number_format((int) $rule->reward_value).' ت';
            $kb->addRow(new InlineKeyboardButton(
                ($rule->is_active ? '🟢 ' : '🔴 ').$rule->name.' · '.$reward.' · '.$this->scopeBadge($rule->applies_to),
                callback_data: "cb:{$rule->id}",
            ));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:payrules'));

        $context->bot->editMessageText(
            text: "🎁 کش‌بک\n━━━━━━━━━━━━━━\n"
                ."برای هر روش پرداخت چند پلهٔ مبلغی بسازید؛ برای هر پرداخت، دقیق‌ترین روش و بالاترین پلهٔ واجد شرایط اعمال می‌شود.\n\n"
                ."هر قانون می‌تواند روی «شارژ کیف پول»، «خرید سرویس» یا هر دو اعمال شود — از صفحهٔ خود قانون تغییرش دهید.\n\n"
                .'📋 قوانین: '.$rules->count()."\n💰 مجموع کش‌بک پرداخت‌شده: ".number_format((int) $paid).' تومان',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** The questions of a new rule. When it runs and for how long are set on its card: most rules start now and stay. */
    private const STEPS = 6;

    /** What «✏️» on a rule's card opens, field by field → the step that asks it. */
    private const FIELDS = [
        'name' => '🏷 نام', 'rail' => '💳 روش پرداخت', 'min' => '⬇️ حداقل مبلغ', 'type' => '🎁 مقدار پاداش',
        'cap' => '⬆️ سقف پاداش', 'start' => '🗓 شروع', 'end' => '🏁 پایان',
    ];

    public function create(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['cashback_wizard' => [], 'step_trail' => []])]);
        $this->askField($context, $admin->fresh() ?? $admin, 'name', edit: true);
    }

    /** One field of a saved rule. Changing a percentage used to mean answering all eight questions again. */
    public function edit(BotContext $context, string $field, int $id): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $rule = PaymentCashbackRule::where('tenant_id', $context->tenant->id)->find($id);
        if (! $rule || ! isset(self::FIELDS[$field])) {
            $context->bot->answerCallbackQuery(text: 'قانون یافت نشد.', show_alert: true);

            return;
        }
        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['step_trail' => [], 'cashback_wizard' => [
            'edit_id' => $rule->id, 'only' => $field, 'name' => $rule->name, 'rail' => $rule->rail,
            'min_amount' => (int) $rule->min_amount, 'reward_type' => $rule->reward_type,
            'reward_value' => (float) $rule->reward_value, 'max_reward' => $rule->max_reward,
            'starts_at' => $rule->starts_at?->format('Y-m-d H:i:s'), 'ends_at' => $rule->ends_at?->format('Y-m-d H:i:s'),
        ]])]);
        $this->askField($context, $admin->fresh() ?? $admin, $field, edit: true);
    }

    /** The one-tap answers under a typed step (StepRenderer::CHOICES) — the same handlers a typed answer reaches. */
    public function quick(BotContext $context, string $field): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $admin = $context->user();
        $step = ['name' => 'cbname', 'min' => 'cbmin', 'cap' => 'cbcap', 'start' => 'cbstart', 'end' => 'cbend'][$field] ?? null;
        if ($step === null || ($admin->meta['awaiting'] ?? null) !== $step) {
            $context->bot->answerCallbackQuery(text: 'این مرحله دیگر فعال نیست.', show_alert: true);

            return;
        }
        $context->bot->answerCallbackQuery();
        match ($field) {
            'name' => $this->saveName($context, $admin, self::AUTO_NAME),
            'min' => $this->saveMinimum($context, $admin, '0'),
            'cap' => $this->saveCap($context, $admin, '0'),
            'start' => $this->saveStart($context, $admin, '-'),
            'end' => $this->saveEnd($context, $admin, '-'),
        };
    }

    private const AUTO_NAME = 'خودکار';

    private function askField(BotContext $context, BotUser $admin, string $field, bool $edit = false): void
    {
        $wizard = $admin->meta['cashback_wizard'] ?? [];
        $only = isset($wizard['only']);
        $at = fn (int $step): array => $only ? [0, 0] : [$step, self::STEPS];
        $now = fn (?string $value): string => $only ? "\n\n📌 مقدار فعلی: {$value}" : '';
        $toman = fn (int $n): string => $n > 0 ? AdminFormat::money($n) : 'ندارد';

        if ($field === 'rail' || $field === 'type') {
            $kb = new InlineKeyboardMarkup;
            if ($field === 'rail') {
                $this->railRows($context, $kb);
                $text = "🎁 این کش‌بک روی کدام روش پرداخت باشد؟\n\n«همه» یعنی کارت‌به‌کارت و همهٔ درگاه‌ها. استارز و واریز دستی ارز دیجیتال کش‌بک ندارند.";
            } else {
                $kb->addRow(new InlineKeyboardButton('٪ درصدی', callback_data: 'cbtype:percent'), new InlineKeyboardButton('💵 مبلغ ثابت', callback_data: 'cbtype:fixed'));
                $text = '🎁 پاداش چطور حساب شود؟';
            }
            $kb->addRow(...array_values(array_filter([
                $only ? null : new InlineKeyboardButton('◀️ مرحله قبل', callback_data: 'wizback'),
                new InlineKeyboardButton('❌ لغو', callback_data: 'cancel'),
            ])));
            $text = $this->steps->prompt($text, ...$at($field === 'rail' ? 2 : 4));
            $edit ? $context->bot->editMessageText(text: $text, reply_markup: $kb) : $context->bot->sendMessage(text: $text, reply_markup: $kb);
            $context->bot->answerCallbackQuery();

            return;
        }

        [$state, $prompt, $step] = match ($field) {
            'name' => ['cbname', '🎁 یک نام کوتاه برای این قانون بفرستید (فقط خودتان می‌بینید)، یا بگذارید ربات خودش نام بگذارد.'.$now($wizard['name'] ?? null), 1],
            'min' => ['cbmin', '🎁 از چه مبلغی به بالا کش‌بک بدهد؟ به تومان بفرستید؛ مثلاً «۵۰۰ هزار».'.$now($toman((int) ($wizard['min_amount'] ?? 0))), 3],
            'value' => ['cbvalue', ($wizard['reward_type'] ?? '') === 'percent'
                ? '🎁 چند درصد به کیف پول مشتری برگردد؟ مثلاً 10 یا 7.5'
                : '🎁 چند تومان به کیف پول مشتری برگردد؟ مثلاً «۵۰ هزار». (هیچ‌وقت بیشتر از خود پرداخت نمی‌شود)', 5],
            'cap' => ['cbcap', '🎁 بیشترین پاداش هر پرداخت چند تومان باشد؟ سقف نمی‌گذارد یک پرداخت بزرگ همهٔ سودتان را ببرد.'.$now($toman((int) ($wizard['max_reward'] ?? 0))), 6],
            'start' => ['cbstart', "🗓 از چه زمانی شروع شود؟\nمثلاً 1405/06/12 یا 1405/06/12 09:30".$now(Jalali::dateTime($wizard['starts_at'] ?? null, 'فوری')), 0],
            'end' => ['cbend', "🏁 تا چه زمانی فعال باشد؟\nمثلاً 1405/06/31؛ آن روز را هم کامل حساب می‌کند.".$now(Jalali::dateTime($wizard['ends_at'] ?? null, 'بدون پایان')), 0],
        };
        $this->ask($context, $admin, $state, $prompt, ...[...$at($step), $edit]);
    }

    /** The rails this shop takes money on, so the list is not fourteen names; the rest wait behind one button. */
    private function railRows(BotContext $context, InlineKeyboardMarkup $kb, bool $all = false): void
    {
        $kb->addRow(new InlineKeyboardButton('🌐 همهٔ روش‌ها', callback_data: 'cbrail:all'));
        $own = $context->user()->meta['cashback_wizard']['rail'] ?? null;
        $every = array_values(array_diff(PaymentCashbackService::RAILS, ['all']));
        $live = array_values(array_filter($every, fn (string $rail) => $rail === $own || PaymentRails::live($context->tenant, $rail)));
        $rails = $all || $live === [] ? $every : $live;
        foreach (array_chunk($rails, 2) as $pair) {
            $kb->addRow(...array_map(fn (string $rail) => new InlineKeyboardButton($this->railButton($rail), callback_data: "cbrail:{$rail}"), $pair));
        }
        if (count($rails) < count($every)) {
            $kb->addRow(new InlineKeyboardButton('▾ روش‌های دیگر', callback_data: 'cbrails'));
        }
    }

    public function moreRails(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $kb = new InlineKeyboardMarkup;
        $this->railRows($context, $kb, all: true);
        $kb->addRow(new InlineKeyboardButton('❌ لغو', callback_data: 'cancel'));
        $context->bot->editMessageText(text: '🎁 این کش‌بک روی کدام روش پرداخت باشد؟', reply_markup: $kb);
        $context->bot->answerCallbackQuery();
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
        $this->next($context, $admin, ['name' => $value === self::AUTO_NAME ? null : $value, 'auto_name' => $value === self::AUTO_NAME], 'rail');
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
        if (! array_key_exists('name', $admin->meta['cashback_wizard'] ?? [])) {
            $context->bot->answerCallbackQuery(text: 'فرایند منقضی شده؛ دوباره شروع کنید.', show_alert: true);

            return;
        }
        $this->next($context, $admin, ['rail' => $rail], 'min', edit: true);
    }

    public function saveMinimum(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->admin($context, $admin)) {
            return;
        }
        $amount = Num::toman($value);
        if ($amount === null || $amount > 5000000000) {
            $this->reprompt($context, $admin, 'cbmin', 'مبلغ نامعتبر است. یک عدد بین ۰ تا ۵ میلیارد تومان بفرستید:');

            return;
        }
        $this->next($context, $admin, ['min_amount' => $amount], 'type');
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
        $this->askField($context, $admin->fresh() ?? $admin, 'value', edit: true);
    }

    public function saveValue(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->admin($context, $admin)) {
            return;
        }
        $percent = ($admin->meta['cashback_wizard']['reward_type'] ?? null) === 'percent';
        // A percentage may carry a decimal point and a «٪»; an amount is read as money, where a comma groups thousands —
        // read as a point it turned «50,000» into fifty Toman.
        $number = $percent
            ? Num::decimalOrNull(trim((string) preg_replace('/\s*(?:[%٪]|درصد)\s*$/u', '', trim($value))))
            : Num::toman($value);
        if ($number === null || $number <= 0 || $number > ($percent ? 100 : 5000000000)) {
            $this->reprompt($context, $admin, 'cbvalue', $percent
                ? 'مقدار نامعتبر است؛ یک عدد بیشتر از ۰ و حداکثر ۱۰۰ بفرستید:'
                : 'مقدار نامعتبر است؛ مبلغ را به تومان بفرستید، مثلاً «۵۰ هزار»:');

            return;
        }
        $this->next($context, $admin, ['reward_value' => $number], 'cap');
    }

    public function saveCap(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->admin($context, $admin)) {
            return;
        }
        $cap = Num::toman($value);
        if ($cap === null || $cap > 5000000000) {
            $this->reprompt($context, $admin, 'cbcap', 'سقف نامعتبر است. مبلغ را به تومان بفرستید، یا «بدون سقف» را بزنید:');

            return;
        }
        $this->next($context, $admin, ['max_reward' => $cap > 0 ? $cap : null], null);
    }

    public function saveStart(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->admin($context, $admin)) {
            return;
        }
        $date = trim($value) === '-' ? null : $this->date($value);
        $end = $admin->meta['cashback_wizard']['ends_at'] ?? null;
        if ((trim($value) !== '-' && ! $date) || ($date && $end && $date->gte(Carbon::parse($end)))) {
            $this->reprompt($context, $admin, 'cbstart', 'تاریخ نامعتبر است یا بعد از پایان قانون است. نمونه: 1405/06/12 09:30');

            return;
        }
        $this->next($context, $admin, ['starts_at' => $date?->format('Y-m-d H:i:s')], null);
    }

    public function saveEnd(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->admin($context, $admin)) {
            return;
        }
        $date = trim($value) === '-' ? null : $this->date($value, endOfDay: true);
        $start = $admin->meta['cashback_wizard']['starts_at'] ?? null;
        if ((trim($value) !== '-' && ! $date) || ($date && $start && $date->lte(Carbon::parse($start)))) {
            $this->reprompt($context, $admin, 'cbend', 'پایان باید معتبر و بعد از زمان شروع باشد. نمونه: 1405/06/31');

            return;
        }
        $this->next($context, $admin, ['ends_at' => $date?->format('Y-m-d H:i:s')], null);
    }

    /** Keep the answer, then: the next question of a new rule — or the save, when it was the last or the only one asked. */
    private function next(BotContext $context, BotUser $admin, array $values, ?string $then, bool $edit = false): void
    {
        $this->put($admin, $values, null);
        $admin = $admin->fresh() ?? $admin;
        if ($then !== null && ! isset($admin->meta['cashback_wizard']['only'])) {
            $this->askField($context, $admin, $then, $edit);

            return;
        }
        $this->persist($context, $admin);
    }

    private function persist(BotContext $context, BotUser $admin): void
    {
        $wizard = $admin->meta['cashback_wizard'] ?? [];
        $attributes = [
            'rail' => $wizard['rail'] ?? null, 'min_amount' => $wizard['min_amount'] ?? null,
            'reward_type' => $wizard['reward_type'] ?? null, 'reward_value' => $wizard['reward_value'] ?? null,
        ];
        if (in_array(null, $attributes, true)) {
            $context->bot->sendMessage(text: 'اطلاعات ناقص است؛ قانون را دوباره بسازید.', reply_markup: $this->backTo('admin:cashback'));

            return;
        }
        $attributes += ['max_reward' => $wizard['max_reward'] ?? null, 'starts_at' => $wizard['starts_at'] ?? null, 'ends_at' => $wizard['ends_at'] ?? null];
        $attributes['name'] = trim((string) ($wizard['name'] ?? '')) ?: $this->rewardText((string) $attributes['reward_type'], (float) $attributes['reward_value']).' · '.$this->railLabel((string) $attributes['rail']);

        $rule = ! empty($wizard['edit_id'])
            ? PaymentCashbackRule::where('tenant_id', $context->tenant->id)->find($wizard['edit_id'])
            : new PaymentCashbackRule(['tenant_id' => $context->tenant->id, 'is_active' => true]);
        if (! $rule) {
            $context->bot->sendMessage(text: 'قانون یافت نشد.', reply_markup: $this->backTo('admin:cashback'));

            return;
        }
        $rule->fill($attributes)->save();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['cashback_wizard' => null, 'awaiting' => null, 'step_trail' => []])]);
        AuditLog::record($context->tenant->id, 'payment_cashback.saved', (int) $admin->telegram_id, $rule);

        // The rule itself, with everything on it one tap from being changed — not a «saved» that has to be looked up.
        [$text, $kb] = $this->card($rule->fresh() ?? $rule);
        $context->bot->sendMessage(text: "✅ ذخیره شد.\n\n".$text, reply_markup: $kb);
    }

    private function rewardText(string $type, float $value): string
    {
        return $type === 'percent'
            ? Num::persian(rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.')).'٪'
            : AdminFormat::money((int) $value);
    }

    /** @return array{0: string, 1: InlineKeyboardMarkup} */
    private function card(PaymentCashbackRule $rule): array
    {
        $id = $rule->id;
        $edit = fn (string $field): InlineKeyboardButton => new InlineKeyboardButton('✏️ '.self::FIELDS[$field], callback_data: "cbset:{$field}:{$id}");
        $kb = new InlineKeyboardMarkup()
            ->addRow($edit('type'), $edit('min'))
            ->addRow($edit('cap'), $edit('rail'))
            ->addRow($edit('start'), $edit('end'))
            ->addRow($edit('name'))
            ->addRow(new InlineKeyboardButton('🔁 شامل: '.$this->scopeLabel($rule->applies_to), callback_data: "cbscope:{$id}"))
            ->addRow(new InlineKeyboardButton($rule->is_active ? '🔴 غیرفعال‌کردن' : '🟢 فعال‌کردن', callback_data: "cbtoggle:{$id}"))
            ->addRow(new InlineKeyboardButton('🗑 حذف قانون', callback_data: "cbdelask:{$id}", style: Ui::DESTRUCTIVE))
            ->addRow(new InlineKeyboardButton('🔙 قوانین کش‌بک', callback_data: 'admin:cashback'));

        // What it means for one real payment, because «۱۰٪، حداقل ۵۰۰ هزار، سقف ۱۰۰ هزار» is not how anybody checks a rule.
        $example = max(1_000_000, (int) $rule->min_amount);

        return [Ui::screen('🎁 '.$rule->name,
            Ui::field('⚡️', 'وضعیت', $this->status($rule)),
            Ui::field('💳', 'روش', $this->railLabel($rule->rail)),
            Ui::field('🔁', 'شامل', $this->scopeLabel($rule->applies_to)),
            Ui::field('🎁', 'پاداش', $this->rewardText($rule->reward_type, (float) $rule->reward_value)),
            Ui::field('⬇️', 'حداقل مبلغ', $rule->min_amount > 0 ? AdminFormat::money((int) $rule->min_amount) : 'ندارد'),
            Ui::field('⬆️', 'سقف پاداش', $rule->max_reward ? AdminFormat::money((int) $rule->max_reward) : 'ندارد'),
            Ui::field('🗓', 'شروع', Jalali::dateTime($rule->starts_at, 'فوری')),
            Ui::field('🏁', 'پایان', Jalali::dateTime($rule->ends_at, 'ندارد')),
            '',
            '🧮 مثال: از پرداخت '.AdminFormat::money($example).'، '.AdminFormat::money(app(PaymentCashbackService::class)->calculate($rule, $example)).' به کیف پول مشتری برمی‌گردد.',
            '',
            Ui::field('📊', 'تا امروز', AdminFormat::num($rule->redemptions()->count()).' بار · '.AdminFormat::money((int) $rule->redemptions()->sum('reward_amount'))),
        ), $kb];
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
        [$text, $kb] = $this->card($rule);
        $context->bot->editMessageText(text: $text, reply_markup: $kb);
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
        $kb = new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton('✅ بله، حذف کن', callback_data: "cbdel:{$id}", style: Ui::DESTRUCTIVE))
            ->addRow(new InlineKeyboardButton('❌ انصراف', callback_data: "cb:{$id}"));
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

    /** «1405/06/12» or «1405/06/12 09:30»; a Gregorian date (2026-09-03) is still read, as it always was. */
    private function date(string $value, bool $endOfDay = false): ?Carbon
    {
        if (preg_match('/^(\d{4}[\/.\-]\d{1,2}[\/.\-]\d{1,2})(?:\s+(\d{1,2}):(\d{2}))?$/', trim(Num::normalize($value)), $m) !== 1) {
            return null;
        }
        [$year, $month, $day] = array_map(intval(...), preg_split('/[\/.\-]/', $m[1]) ?: []);
        $date = $year < 1700 ? Jalali::parseDate($m[1]) : (checkdate($month, $day, $year) ? Carbon::create($year, $month, $day) : null);
        if (! $date) {
            return null;
        }
        if (! isset($m[2])) {
            return $endOfDay ? $date->copy()->endOfDay() : $date->copy()->startOfDay();
        }

        return (int) $m[2] < 24 && (int) $m[3] < 60 ? $date->copy()->setTime((int) $m[2], (int) $m[3]) : null;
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
            'all' => 'کارت و همهٔ درگاه‌ها', 'card' => 'کارت‌به‌کارت', 'gateway' => 'درگاه پرداخت',
            'customgw' => 'درگاه سفارشی', 'crypto' => 'Cryptomus', 'nowpay' => 'NowPayments',
            'plisio' => 'Plisio', 'hooshpay' => 'هوش‌پی', 'tonpays' => 'تون‌پی',
            'variza' => 'واریزا', 'cubepay' => 'کیوب‌پی', 'iranpay' => 'ایران‌پی', 'abangateway' => 'آبان‌گیت‌وی',
            'cubecrypto' => 'کیوب‌پی (ارز دیجیتال)',
            default => Payment::railLabel($rail, $rail),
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
