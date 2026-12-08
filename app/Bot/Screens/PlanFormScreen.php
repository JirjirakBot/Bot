<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\Plan;
use App\Models\PlanField;
use App\Support\Num;
use App\Support\Ui;
use Illuminate\Database\Eloquent\Collection;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «📝 فرم سفارش» — the questions a product asks before it can be sold.
 *
 * ── Why this form is a list plus a step-by-step wizard ──────────────────────────────────
 *
 * A list with a ➕ button, and one question per step when adding. The temptation with a form builder
 * is the one-message shortcut — «label|type|required» — and it fails on exactly the input a form
 * builder exists to collect: a seller whose question is «نام و نام خانوادگی؟» cannot type a label
 * containing the separator, and finds out when the field comes out wrong.
 *
 * The `choice` options get the same treatment for the same reason, and it is the sharper case: the
 * obvious design is «گزینه‌ها را با کاما بفرستید», and then a shop selling in two currencies cannot
 * offer «۱٬۰۰۰ تومان» as an option. So options are collected one per message, listed as they
 * accumulate, each with its own 🗑.
 *
 * ── What the wizard asks, and what it does not ──────────────────────────────────────────────
 *
 *   1. label      — what the customer is asked
 *   2. type       — buttons, with a line under each saying what it is for
 *   3. options    — only for `choice`, one per message, minimum two
 *   4. required?  — two buttons
 *   5. help       — one line under the prompt, skippable
 *
 * Number bounds are NOT in the wizard. They belong to one type, most sellers do not want them, and a
 * wizard that asks everything any field could need is the thing sellers abandon halfway. They sit on
 * the field's own card, where a seller who wants them goes looking.
 */
class PlanFormScreen extends BotScreen
{
    /** Where a half-built field lives while the seller is being asked about it. */
    private const WIZARD = 'planfield_wizard';

    /** A form longer than this is a questionnaire, and a customer abandons it. */
    private const MAX_FIELDS = 12;

    // ── the list ────────────────────────────────────────────────────────────────────────────

    /**
     * «📝 فرم سفارش» reached by SEARCH rather than from a product.
     *
     * A form belongs to one product, so there is no single screen for «the form» — but a seller who
     * types «فرم سفارش» into the admin search is looking for exactly this feature and has no way to
     * know it lives on a product card. So the search lands here: the products, each one tap from its
     * own form, with the count of questions it already asks.
     */
    public function picker(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $plans = Plan::where('tenant_id', $context->tenant->id)
            ->where('is_manual', true)
            ->orderBy('sort_order')->orderBy('id')->take(40)->get();

        $counts = PlanField::whereIn('plan_id', $plans->pluck('id'))
            ->selectRaw('plan_id, count(*) as n')->groupBy('plan_id')->pluck('n', 'plan_id');

        $kb = InlineKeyboardMarkup::make();
        foreach ($plans as $plan) {
            $n = (int) ($counts[$plan->id] ?? 0);
            $kb->addRow(InlineKeyboardButton::make(
                Ui::label((string) $plan->name, 34).($n > 0 ? ' · '.Num::persian((string) $n).' سؤال' : ''),
                callback_data: "pform:{$plan->id}",
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:manual'));

        $context->bot->editMessageText(
            text: Ui::screen('📝 فرم سفارش',
                $plans->isEmpty()
                    ? 'هنوز محصول آماده‌ای ندارید. اول از «🛍 سرویس‌های آماده» یک محصول بسازید.'
                    : 'فرم متعلق به یک محصول است. محصولی را انتخاب کنید تا سؤال‌هایش را بسازید.',
                '',
                'سؤال‌ها پیش از پرداخت از مشتری پرسیده می‌شوند، پس سفارشی که پولش می‌آید کامل و آمادهٔ انجام است.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function index(BotContext $context, int $planId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $plan = $this->find($context, $planId);
        if (! $plan) {
            return;
        }

        $fields = $this->fieldsOf($plan);
        $kb = InlineKeyboardMarkup::make();

        foreach ($fields as $i => $field) {
            $kb->addRow(InlineKeyboardButton::make($this->rowLabel($field, $i + 1), callback_data: "pf:{$field->id}"));
            // Reorder and delete on their own row, so the question itself stays one tappable line
            // rather than a label squeezed between three glyphs.
            $row = [];
            if ($i > 0) {
                $row[] = InlineKeyboardButton::make('⬆️', callback_data: "pfup:{$field->id}");
            }
            if ($i < $fields->count() - 1) {
                $row[] = InlineKeyboardButton::make('⬇️', callback_data: "pfdown:{$field->id}");
            }
            $row[] = InlineKeyboardButton::make('🗑', callback_data: "pfdelask:{$field->id}", style: Ui::DESTRUCTIVE);
            $kb->addRow(...$row);
        }

        if ($fields->count() < self::MAX_FIELDS) {
            $kb->addRow(InlineKeyboardButton::make('➕ افزودن سؤال', callback_data: "pfadd:{$plan->id}"));
        }
        if ($fields->isNotEmpty()) {
            $kb->addRow(InlineKeyboardButton::make('👁 پیش‌نمایش فرم', callback_data: "pfpreview:{$plan->id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "manualmore:{$plan->id}"));

        $lines = $fields->isEmpty()
            ? [
                'این محصول هیچ سؤالی نمی‌پرسد و مستقیم به پرداخت می‌رود.',
                '',
                'اگر برای تحویل به چیزی از مشتری نیاز دارید — شناسهٔ بازیکن، ایمیل، لینک پیج — همین‌جا بپرسید. سؤال‌ها *پیش از پرداخت* پرسیده می‌شوند، پس سفارشی که پولش می‌آید کامل و قابل انجام است.',
            ]
            : [
                Ui::field('❓', 'تعداد سؤال', Num::persian((string) $fields->count())
                    .' ('.Num::persian((string) $fields->where('is_required', true)->count()).' الزامی)'),
                '',
                'به همین ترتیب از مشتری پرسیده می‌شود، یکی در هر پیام، پیش از پرداخت.',
            ];

        $context->bot->editMessageText(
            text: Ui::screen('📝 فرم سفارش · '.Ui::label((string) $plan->name, 26), ...$lines),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    private function rowLabel(PlanField $field, int $position): string
    {
        return Num::persian((string) $position).'. '.Ui::label((string) $field->label, 30)
            .' · '.$field->typeLabel()
            .($field->is_required ? '' : ' · اختیاری');
    }

    /** The customer's view, without a sale. The one way a seller checks their own form. */
    public function preview(BotContext $context, int $planId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $plan = $this->find($context, $planId);
        if (! $plan) {
            return;
        }

        $lines = [];
        foreach ($this->fieldsOf($plan) as $i => $field) {
            $lines[] = Ui::field('❓', 'سؤال '.Num::persian((string) ($i + 1)), (string) $field->label
                .($field->is_required ? '' : ' (اختیاری)'));
            if (($help = trim((string) $field->help)) !== '') {
                $lines[] = '   💡 '.$help;
            }
            if ($field->wantsChoice()) {
                $lines[] = '   🔘 '.implode(' · ', $field->choices());
            }
            if ($field->type === PlanField::NUMBER && ($field->min_value !== null || $field->max_value !== null)) {
                $lines[] = '   🔢 '.trim(
                    ($field->min_value !== null ? 'از '.Num::persian((string) $field->min_value).' ' : '')
                    .($field->max_value !== null ? 'تا '.Num::persian((string) $field->max_value) : '')
                );
            }
            $lines[] = '';
        }
        $lines[] = 'بعد از این سؤال‌ها، پیش‌فاکتور و روش پرداخت می‌آید.';

        $context->bot->editMessageText(
            text: Ui::screen('👁 مشتری این را می‌بیند', ...$lines),
            reply_markup: $this->backTo("pform:{$plan->id}", '🔙 بازگشت'),
        );
        $context->bot->answerCallbackQuery();
    }

    // ── adding one ──────────────────────────────────────────────────────────────────────────

    public function add(BotContext $context, int $planId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $plan = $this->find($context, $planId);
        if (! $plan) {
            return;
        }
        if ($this->fieldsOf($plan)->count() >= self::MAX_FIELDS) {
            $context->bot->answerCallbackQuery(
                text: 'بیشتر از '.Num::persian((string) self::MAX_FIELDS).' سؤال برای یک محصول زیاد است.',
                show_alert: true,
            );

            return;
        }

        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], [self::WIZARD => ['plan' => (int) $plan->id]])]);

        $this->ask($context, $admin->fresh() ?? $admin, "pflabel:{$plan->id}",
            "📝 سؤال تازه\nچه چیزی از مشتری بپرسیم؟ خودِ سؤال را بفرستید — مثلاً «شناسهٔ بازیکن شما؟»:",
            1, 4, edit: true);
    }

    public function saveLabel(BotContext $context, BotUser $admin, string $payload, string $value): void
    {
        if (! $this->guards->owner($context->tenant, (int) $admin->telegram_id, 'catalog')->allowed) {
            return;
        }

        $plan = $this->planFor($context, (int) $payload);
        if (! $plan) {
            return;
        }

        $label = Ui::clean($value);
        if (mb_strlen($label) < 3) {
            $this->reask($context, $admin, "pflabel:{$plan->id}", '❌ سؤال خیلی کوتاه است. کامل بنویسید:');

            return;
        }

        $this->remember($admin, ['plan' => (int) $plan->id, 'label' => mb_substr($label, 0, 120)]);
        $this->askType($context, $plan);
    }

    private function askType(BotContext $context, Plan $plan): void
    {
        $kb = InlineKeyboardMarkup::make();
        foreach (PlanField::TYPES as $type => $label) {
            $kb->addRow(InlineKeyboardButton::make($label, callback_data: "pftype:{$plan->id}:{$type}"));
        }
        $kb->addRow(InlineKeyboardButton::make('✖️ انصراف', callback_data: "pform:{$plan->id}"));

        $lines = ['۲ از ۴ — جواب این سؤال چه شکلی است؟', ''];
        // The question as the seller typed it, one step back: a password-shaped question is steered
        // to «🔒 اطلاعات محرمانه», and the primary email's password is called out for what it is.
        $asked = (string) ($this->wizardOf($context->user())['label'] ?? '');
        if (PlanField::asksForEmailPassword($asked)) {
            $lines[] = '⚠️ این سؤال رمز ایمیل مشتری را می‌خواهد. رمز ایمیل کلید همهٔ حساب‌های اوست (بازیابی رمز همهٔ سرویس‌ها از همان ایمیل است)؛ اگر لو برود، همه‌چیزش در خطر است. بهتر است آن را نپرسید و فقط چیزی را بخواهید که برای همین تحویل لازم است.';
            $lines[] = '';
        } elseif (PlanField::soundsSecret($asked)) {
            $lines[] = '🔒 این سؤال رمز یا کد می‌خواهد؛ نوع «اطلاعات محرمانه» را انتخاب کنید تا رمزنگاری شود و بعد از تحویل پاک شود.';
            $lines[] = '';
        }
        foreach (PlanField::TYPES as $type => $label) {
            $lines[] = $label.' — '.(PlanField::TYPE_HINTS[$type] ?? '');
        }

        $context->bot->editMessageText(text: Ui::screen('📝 نوع پاسخ', ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function pickType(BotContext $context, int $planId, string $type): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $plan = $this->find($context, $planId);
        if (! $plan || ! isset(PlanField::TYPES[$type])) {
            return;
        }

        $admin = $context->user();
        $wizard = $this->wizardOf($admin);
        if (($wizard['label'] ?? null) === null) {
            $this->expired($context, $plan);

            return;
        }

        $wizard['type'] = $type;
        $this->remember($admin, $wizard);

        // A choice with no options is a question nobody can answer, so its options are asked as part
        // of creating it rather than left to be discovered missing at checkout.
        if ($type === PlanField::CHOICE) {
            $this->options($context, $plan);

            return;
        }

        $this->askRequired($context, $plan);
    }

    // ── the options of a choice, one per message ────────────────────────────────────────────

    /** The accumulating list, redrawn after every addition and deletion. Also `pfoptlist:{plan}`. */
    public function options(BotContext $context, int|Plan $plan): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $plan = $plan instanceof Plan ? $plan : $this->find($context, $plan);
        if (! $plan) {
            return;
        }

        $admin = $context->user();
        $wizard = $this->wizardOf($admin);
        if (($wizard['label'] ?? null) === null) {
            $this->expired($context, $plan);

            return;
        }

        $options = array_values(array_filter((array) ($wizard['options'] ?? []), fn ($o) => is_string($o) && $o !== ''));

        $kb = InlineKeyboardMarkup::make();
        foreach ($options as $i => $option) {
            $kb->addRow(
                Ui::inert('🔘 '.Ui::label($option, 28)),
                InlineKeyboardButton::make('🗑', callback_data: "pfoptdrop:{$plan->id}:{$i}", style: Ui::DESTRUCTIVE),
            );
        }
        if (count($options) < PlanField::MAX_OPTIONS) {
            $kb->addRow(InlineKeyboardButton::make('➕ افزودن گزینه', callback_data: "pfoptadd:{$plan->id}"));
        }
        if (count($options) >= 2) {
            $kb->addRow(InlineKeyboardButton::make('✅ همین‌ها کافی است', callback_data: "pfoptdone:{$plan->id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('✖️ انصراف', callback_data: "pform:{$plan->id}"));

        $context->bot->editMessageText(
            text: Ui::screen('🔘 گزینه‌های «'.Ui::label((string) ($wizard['label'] ?? ''), 24).'»',
                $options === []
                    ? 'هنوز گزینه‌ای ندارد. با «➕ افزودن گزینه» یکی‌یکی اضافه کنید.'
                    : Ui::field('🔘', 'گزینه‌ها', Num::persian((string) count($options)).' تا'),
                '',
                'مشتری روی یکی از این دکمه‌ها می‌زند و نمی‌تواند چیز دیگری بنویسد. حداقل دو گزینه لازم است.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function askOption(BotContext $context, int $planId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $plan = $this->find($context, $planId);
        if (! $plan) {
            return;
        }

        $this->ask($context, $context->user(), "pfoptnew:{$plan->id}",
            "➕ گزینهٔ تازه\nمتن یک گزینه را بفرستید (فقط همان یکی):", edit: true);
    }

    public function saveOption(BotContext $context, BotUser $admin, string $payload, string $value): void
    {
        if (! $this->guards->owner($context->tenant, (int) $admin->telegram_id, 'catalog')->allowed) {
            return;
        }

        $plan = $this->planFor($context, (int) $payload);
        if (! $plan) {
            return;
        }

        $option = Ui::clean($value);
        $wizard = $this->wizardOf($admin);
        $options = array_values(array_filter((array) ($wizard['options'] ?? []), fn ($o) => is_string($o) && $o !== ''));

        if ($option === '' || mb_strlen($option) > 60) {
            $this->reask($context, $admin, "pfoptnew:{$plan->id}", '❌ متن گزینه باید بین ۱ تا ۶۰ نویسه باشد:');

            return;
        }
        if (in_array($option, $options, true)) {
            $this->reask($context, $admin, "pfoptnew:{$plan->id}", '❌ این گزینه از قبل هست. یکی دیگر بفرستید:');

            return;
        }

        $options[] = mb_substr($option, 0, 60);
        $wizard['options'] = $options;
        $this->remember($admin, $wizard);

        // Back to the list rather than straight on to another question: the seller sees what they
        // have built so far, and decides themselves whether it needs another. Sent, not edited: this
        // is a text step, and the only message in hand is the admin's own.
        $this->wizard->arm($admin->fresh() ?? $admin, '');
        $context->bot->sendMessage(
            text: '✅ گزینهٔ «'.Ui::label($option, 30).'» اضافه شد.',
            reply_markup: $this->backTo("pfoptlist:{$plan->id}", '🔘 گزینه‌ها ('.Num::persian((string) count($options)).')'),
        );
    }

    public function dropOption(BotContext $context, int $planId, int $index): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $plan = $this->find($context, $planId);
        if (! $plan) {
            return;
        }

        $admin = $context->user();
        $wizard = $this->wizardOf($admin);
        $options = array_values(array_filter((array) ($wizard['options'] ?? []), fn ($o) => is_string($o) && $o !== ''));
        unset($options[$index]);
        $wizard['options'] = array_values($options);
        $this->remember($admin, $wizard);

        $this->options($context, $plan);
    }

    public function optionsDone(BotContext $context, int $planId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $plan = $this->find($context, $planId);
        if (! $plan) {
            return;
        }

        $options = array_values(array_filter((array) ($this->wizardOf($context->user())['options'] ?? []),
            fn ($o) => is_string($o) && $o !== ''));
        if (count($options) < 2) {
            $context->bot->answerCallbackQuery(text: 'حداقل دو گزینه لازم است.', show_alert: true);

            return;
        }

        $this->askRequired($context, $plan);
    }

    // ── required, and the help line ─────────────────────────────────────────────────────────

    private function askRequired(BotContext $context, Plan $plan): void
    {
        $context->bot->editMessageText(
            text: Ui::screen('❓ الزامی است؟',
                '۳ از ۴ — اگر مشتری این را جواب ندهد، سفارش باید متوقف شود؟',
                '',
                '🔒 الزامی: بدون جواب، خرید ادامه پیدا نمی‌کند.',
                '➖ اختیاری: مشتری می‌تواند از آن رد شود.',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(
                    InlineKeyboardButton::make('🔒 الزامی', callback_data: "pfreq:{$plan->id}:1"),
                    InlineKeyboardButton::make('➖ اختیاری', callback_data: "pfreq:{$plan->id}:0"),
                )
                ->addRow(InlineKeyboardButton::make('✖️ انصراف', callback_data: "pform:{$plan->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    public function pickRequired(BotContext $context, int $planId, int $required): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $plan = $this->find($context, $planId);
        if (! $plan) {
            return;
        }

        $admin = $context->user();
        $wizard = $this->wizardOf($admin);
        if (($wizard['label'] ?? null) === null) {
            $this->expired($context, $plan);

            return;
        }

        $wizard['required'] = $required === 1;
        $this->remember($admin, $wizard);

        // Armed and drawn by hand rather than through `ask()`, because this step's keyboard carries a
        // «رد کردن» the standard wizard row has no slot for — and a step whose whole point is that
        // it is optional must say so on a button, not in a sentence asking for a dash.
        $this->wizard->arm($admin->fresh() ?? $admin, "pfhelp:{$plan->id}");
        $context->bot->editMessageText(
            text: $this->steps->prompt(
                "💡 راهنما (اختیاری)\nیک خط کوتاه که زیر سؤال به مشتری نشان داده می‌شود — مثلاً «در تنظیمات بازی، بالای صفحه».",
                4, 4,
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('⏭ رد کردن و ثبت سؤال', callback_data: "pfhelpskip:{$plan->id}"))
                ->addRow(InlineKeyboardButton::make('✖️ انصراف', callback_data: "pform:{$plan->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    public function saveHelp(BotContext $context, BotUser $admin, string $payload, string $value): void
    {
        if (! $this->guards->owner($context->tenant, (int) $admin->telegram_id, 'catalog')->allowed) {
            return;
        }

        $plan = $this->planFor($context, (int) $payload);
        if (! $plan) {
            return;
        }

        $wizard = $this->wizardOf($admin);
        $wizard['help'] = mb_substr(Ui::clean($value), 0, 200);
        $this->remember($admin, $wizard);

        $this->create($context, $admin->fresh() ?? $admin, $plan);
    }

    public function skipHelp(BotContext $context, int $planId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $plan = $this->find($context, $planId);
        if (! $plan) {
            return;
        }

        $this->create($context, $context->user(), $plan);
    }

    private function create(BotContext $context, BotUser $admin, Plan $plan): void
    {
        $wizard = $this->wizardOf($admin);
        $label = trim((string) ($wizard['label'] ?? ''));
        $type = (string) ($wizard['type'] ?? PlanField::TEXT);

        if ($label === '' || ! isset(PlanField::TYPES[$type])) {
            $this->expired($context, $plan);

            return;
        }

        $options = $type === PlanField::CHOICE
            ? array_values(array_filter((array) ($wizard['options'] ?? []), fn ($o) => is_string($o) && $o !== ''))
            : null;

        PlanField::create([
            'tenant_id' => $plan->tenant_id,
            'plan_id' => $plan->id,
            'key' => PlanField::keyFor($plan, $label),
            'label' => $label,
            'type' => $type,
            'options' => $options,
            'is_required' => (bool) ($wizard['required'] ?? true),
            'help' => ($help = trim((string) ($wizard['help'] ?? ''))) === '' ? null : $help,
            'sort_order' => (int) (PlanField::where('plan_id', $plan->id)->max('sort_order') ?? 0) + 1,
        ]);

        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);

        // Reached from a tap («⏭ رد کردن») or from typing the help line. Only the tap has a
        // message of ours to redraw; the typed path gets a fresh message, house style.
        if ($context->bot->callbackQuery() !== null) {
            $context->bot->answerCallbackQuery(text: 'سؤال اضافه شد.');
            $this->index($context, (int) $plan->id);

            return;
        }
        $context->bot->sendMessage(
            text: '✅ سؤال «'.Ui::label($label, 30).'» اضافه شد.',
            reply_markup: $this->backTo("pform:{$plan->id}", '📝 فرم سفارش'),
        );
    }

    // ── one field ───────────────────────────────────────────────────────────────────────────

    public function detail(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $field = $this->field($context, $id);
        if (! $field) {
            return;
        }

        $lines = [
            Ui::field('❓', 'سؤال', (string) $field->label),
            Ui::field('🧩', 'نوع پاسخ', $field->typeLabel()),
            Ui::field('🔒', 'الزامی', $field->is_required ? 'بله' : 'خیر — مشتری می‌تواند رد کند'),
            Ui::field('💡', 'راهنما', trim((string) $field->help) !== '' ? (string) $field->help : '—'),
        ];
        if ($field->type === PlanField::CHOICE) {
            $lines[] = Ui::field('🔘', 'گزینه‌ها', $field->choices() === [] ? '⚠️ هیچ' : implode(' · ', $field->choices()));
        }
        if ($field->type === PlanField::NUMBER) {
            $lines[] = Ui::field('🔢', 'بازهٔ مجاز', match (true) {
                $field->min_value !== null && $field->max_value !== null => Num::persian((string) $field->min_value).' تا '.Num::persian((string) $field->max_value),
                $field->min_value !== null => 'از '.Num::persian((string) $field->min_value).' به بالا',
                $field->max_value !== null => 'تا '.Num::persian((string) $field->max_value),
                default => 'بدون محدودیت',
            });
        }

        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('✏️ متن سؤال', callback_data: "pfset:label:{$field->id}"),
                InlineKeyboardButton::make('💡 راهنما', callback_data: "pfset:help:{$field->id}"),
            )
            ->addRow(InlineKeyboardButton::make(
                $field->is_required ? '➖ اختیاری کن' : '🔒 الزامی کن',
                callback_data: "pftoggle:{$field->id}",
            ));

        if ($field->type === PlanField::CHOICE) {
            $kb->addRow(InlineKeyboardButton::make('🔘 گزینه‌ها', callback_data: "pfopts:{$field->id}"));
        }
        if ($field->type === PlanField::NUMBER) {
            $kb->addRow(
                InlineKeyboardButton::make('🔽 کمترین', callback_data: "pfset:min:{$field->id}"),
                InlineKeyboardButton::make('🔼 بیشترین', callback_data: "pfset:max:{$field->id}"),
            );
        }

        $kb->addRow(InlineKeyboardButton::make('🗑 حذف سؤال', callback_data: "pfdelask:{$field->id}", style: Ui::DESTRUCTIVE))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "pform:{$field->plan_id}"));

        $context->bot->editMessageText(
            text: Ui::screen('❓ '.Ui::label((string) $field->label, 28), ...$lines),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function askField(BotContext $context, string $what, int $id): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $field = $this->field($context, $id);
        if (! $field) {
            return;
        }

        $prompt = match ($what) {
            'label' => "✏️ متن سؤال\nسؤال تازه را بفرستید:",
            'help' => "💡 راهنما\nیک خط کوتاه زیر سؤال. برای برداشتنش، یک خط تیره (-) بفرستید:",
            'min' => "🔽 کمترین عدد مجاز\nعدد را بفرستید. برای برداشتن محدودیت، یک خط تیره (-) بفرستید:",
            'max' => "🔼 بیشترین عدد مجاز\nعدد را بفرستید. برای برداشتن محدودیت، یک خط تیره (-) بفرستید:",
            default => null,
        };
        if ($prompt === null) {
            return;
        }

        $this->ask($context, $context->user(), "pfset:{$what}:{$field->id}", $prompt, edit: true);
    }

    public function saveField(BotContext $context, BotUser $admin, string $payload, string $value): void
    {
        if (! $this->guards->owner($context->tenant, (int) $admin->telegram_id, 'catalog')->allowed) {
            return;
        }

        [$what, $id] = array_pad(explode(':', $payload, 2), 2, '');
        $field = $this->field($context, (int) $id);
        if (! $field) {
            return;
        }

        // «-» is how every clearable field in this bot is cleared, and it is the only value a seller
        // cannot mean literally in any of these three.
        $cleared = trim($value) === '-';

        switch ($what) {
            case 'label':
                $label = Ui::clean($value);
                if (mb_strlen($label) < 3) {
                    $this->reask($context, $admin, "pfset:label:{$field->id}", '❌ سؤال خیلی کوتاه است. کامل بنویسید:');

                    return;
                }
                // The KEY is not regenerated. Orders already placed carry answers addressed by it,
                // and a renamed question is the same question — the seller worded it better.
                $field->update(['label' => mb_substr($label, 0, 120)]);
                break;

            case 'help':
                $field->update(['help' => $cleared ? null : mb_substr(Ui::clean($value), 0, 200)]);
                break;

            case 'min':
            case 'max':
                if ($cleared) {
                    $field->update([$what.'_value' => null]);
                    break;
                }
                $number = Num::intOrNull($value);
                if ($number === null) {
                    $this->reask($context, $admin, "pfset:{$what}:{$field->id}", '❌ فقط عدد بفرستید (یا - برای برداشتن):');

                    return;
                }
                $other = $what === 'min' ? $field->max_value : $field->min_value;
                if ($other !== null && (($what === 'min' && $number > $other) || ($what === 'max' && $number < $other))) {
                    $this->reask($context, $admin, "pfset:{$what}:{$field->id}",
                        '❌ این عدد با سمت دیگرِ بازه نمی‌خواند. دوباره بفرستید:');

                    return;
                }
                $field->update([$what.'_value' => $number]);
                break;

            default:
                return;
        }

        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
        $context->bot->sendMessage(text: '✅ ذخیره شد.', reply_markup: $this->backTo("pf:{$field->id}", '🔙 بازگشت'));
    }

    public function toggleRequired(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $field = $this->field($context, $id);
        if (! $field) {
            return;
        }

        $field->update(['is_required' => ! $field->is_required]);
        $context->bot->answerCallbackQuery(text: $field->fresh()?->is_required ? 'الزامی شد.' : 'اختیاری شد.');
        $this->detail($context, $id);
    }

    /**
     * Move a question up or down.
     *
     * Implemented as a swap of two `sort_order` values rather than a renumber of the whole list, so
     * two admins reordering at once cannot interleave into an order neither asked for.
     */
    public function move(BotContext $context, int $id, int $direction): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $field = $this->field($context, $id);
        if (! $field) {
            return;
        }

        $neighbour = PlanField::where('plan_id', $field->plan_id)
            ->when($direction < 0,
                fn ($q) => $q->where('sort_order', '<', $field->sort_order)->orderByDesc('sort_order'),
                fn ($q) => $q->where('sort_order', '>', $field->sort_order)->orderBy('sort_order'))
            ->first();

        if ($neighbour) {
            $mine = (int) $field->sort_order;
            $field->update(['sort_order' => (int) $neighbour->sort_order]);
            $neighbour->update(['sort_order' => $mine]);
        }

        $context->bot->answerCallbackQuery();
        $this->index($context, (int) $field->plan_id);
    }

    // ── the options of an EXISTING choice field ─────────────────────────────────────────────

    public function fieldOptions(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $field = $this->field($context, $id);
        if (! $field) {
            return;
        }

        $options = $field->choices();
        $kb = InlineKeyboardMarkup::make();
        foreach ($options as $i => $option) {
            $kb->addRow(
                Ui::inert('🔘 '.Ui::label($option, 28)),
                InlineKeyboardButton::make('🗑', callback_data: "pfoptdel:{$field->id}:{$i}", style: Ui::DESTRUCTIVE),
            );
        }
        if (count($options) < PlanField::MAX_OPTIONS) {
            $kb->addRow(InlineKeyboardButton::make('➕ افزودن گزینه', callback_data: "pfoptnew:{$field->id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "pf:{$field->id}"));

        $context->bot->editMessageText(
            text: Ui::screen('🔘 گزینه‌های «'.Ui::label((string) $field->label, 24).'»',
                count($options) < 2
                    ? '⚠️ یک سؤال چندگزینه‌ای بدون حداقل دو گزینه از مشتری پرسیده نمی‌شود و نادیده گرفته می‌شود.'
                    : Ui::field('🔘', 'گزینه‌ها', Num::persian((string) count($options)).' تا'),
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function askFieldOption(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $field = $this->field($context, $id);
        if (! $field) {
            return;
        }

        $this->ask($context, $context->user(), "pfoptput:{$field->id}",
            "➕ گزینهٔ تازه\nمتن یک گزینه را بفرستید (فقط همان یکی):", edit: true);
    }

    public function saveFieldOption(BotContext $context, BotUser $admin, string $payload, string $value): void
    {
        if (! $this->guards->owner($context->tenant, (int) $admin->telegram_id, 'catalog')->allowed) {
            return;
        }

        $field = $this->field($context, (int) $payload);
        if (! $field) {
            return;
        }

        $option = Ui::clean($value);
        $options = $field->choices();

        if ($option === '' || mb_strlen($option) > 60) {
            $this->reask($context, $admin, "pfoptput:{$field->id}", '❌ متن گزینه باید بین ۱ تا ۶۰ نویسه باشد:');

            return;
        }
        if (in_array($option, $options, true)) {
            $this->reask($context, $admin, "pfoptput:{$field->id}", '❌ این گزینه از قبل هست. یکی دیگر بفرستید:');

            return;
        }
        if (count($options) >= PlanField::MAX_OPTIONS) {
            $context->bot->sendMessage(text: 'گزینه‌ها پر است.');

            return;
        }

        $options[] = mb_substr($option, 0, 60);
        $field->update(['options' => $options]);

        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
        $context->bot->sendMessage(
            text: '✅ گزینهٔ «'.Ui::label($option, 30).'» اضافه شد.',
            reply_markup: $this->backTo("pfopts:{$field->id}", '🔘 گزینه‌ها ('.Num::persian((string) count($options)).')'),
        );
    }

    public function deleteFieldOption(BotContext $context, int $id, int $index): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $field = $this->field($context, $id);
        if (! $field) {
            return;
        }

        $options = $field->choices();
        unset($options[$index]);
        $field->update(['options' => array_values($options)]);

        $context->bot->answerCallbackQuery(text: 'حذف شد.');
        $this->fieldOptions($context, $id);
    }

    // ── deleting ────────────────────────────────────────────────────────────────────────────

    public function confirmDelete(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $field = $this->field($context, $id);
        if (! $field) {
            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen('🗑 حذف سؤال',
                Ui::field('❓', 'سؤال', (string) $field->label),
                '',
                'از این به بعد پرسیده نمی‌شود. جواب‌هایی که مشتری‌ها قبلاً داده‌اند روی سفارش‌های خودشان می‌مانند و از بین نمی‌روند.',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(
                    InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "pfdel:{$field->id}", style: Ui::DESTRUCTIVE),
                    InlineKeyboardButton::make('❌ انصراف', callback_data: "pf:{$field->id}"),
                ),
        );
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $field = $this->field($context, $id);
        if (! $field) {
            return;
        }

        $planId = (int) $field->plan_id;
        $field->delete();

        $context->bot->answerCallbackQuery(text: 'حذف شد.');
        $this->index($context, $planId);
    }

    // ── shared ──────────────────────────────────────────────────────────────────────────────

    /**
     * The questions of one product, in the order they are asked.
     *
     * @return Collection<int, PlanField>
     */
    public function fieldsOf(Plan $plan): Collection
    {
        return PlanField::where('plan_id', $plan->id)->orderBy('sort_order')->orderBy('id')->get();
    }

    /** @param array<string,mixed> $data */
    private function remember(BotUser $admin, array $data): void
    {
        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            self::WIZARD => array_merge($this->wizardOf($admin), $data),
        ])]);
    }

    /** @return array<string,mixed> */
    private function wizardOf(BotUser $admin): array
    {
        $wizard = $admin->meta[self::WIZARD] ?? null;

        return is_array($wizard) ? $wizard : [];
    }

    private function find(BotContext $context, int $planId): ?Plan
    {
        $plan = Plan::where('tenant_id', $context->tenant->id)->find($planId);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این محصول پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }

        return $plan;
    }

    /** The same lookup from a TEXT step, which has no callback query to answer. */
    private function planFor(BotContext $context, int $planId): ?Plan
    {
        $plan = Plan::where('tenant_id', $context->tenant->id)->find($planId);
        if (! $plan) {
            $context->bot->sendMessage(text: 'این محصول دیگر وجود ندارد.');
        }

        return $plan;
    }

    private function field(BotContext $context, int $id): ?PlanField
    {
        $field = PlanField::where('tenant_id', $context->tenant->id)->find($id);
        if (! $field) {
            $context->bot->answerCallbackQuery(text: 'این سؤال پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }

        return $field;
    }

    private function expired(BotContext $context, Plan $plan): void
    {
        // Reached from taps (type, required, done) and from typed steps alike. A tap left
        // unanswered spins for a minute on the admin's phone; a text step has nothing to answer.
        if ($context->bot->callbackQuery() !== null) {
            $context->bot->answerCallbackQuery();
        }
        $context->bot->sendMessage(
            text: 'نشست ساخت سؤال منقضی شد. از «➕ افزودن سؤال» دوباره شروع کنید.',
            reply_markup: $this->backTo("pform:{$plan->id}", '🔙 بازگشت'),
        );
    }
}
