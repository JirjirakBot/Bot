<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\ResellerApplicationQuestion;
use App\Support\Num;
use App\Support\ResellerApplications;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «📝 فرم درخواست نمایندگی» — the questions an applicant answers before their application is filed.
 *
 * A shop starts with the built-in set (ResellerApplications::DEFAULTS): sales experience, daily sales,
 * where they sell, how well they know configs, a link, the phone (off), and a free note. Each can be
 * reworded, switched off, made optional, reordered or deleted, and the owner adds their own — one
 * field per step, and a choice's options one per message, never «گزینه‌ها را با کاما بفرستید»
 * (see PlanFormScreen for why it matters most on exactly this kind of screen).
 */
class ResellerFormScreen extends BotScreen
{
    private const SCOPE = 'users';

    private const WIZARD = 'resform_wizard';

    // ── the list ────────────────────────────────────────────────────────────────────────────

    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        $questions = ResellerApplications::questions($context->tenant);
        $kb = InlineKeyboardMarkup::make();
        foreach ($questions as $i => $q) {
            $kb->addRow(InlineKeyboardButton::make(
                Num::persian((string) ($i + 1)).'. '.($q->is_active ? '🟢' : '⚪️').' '.Ui::label((string) $q->label, 28),
                callback_data: "rfq:{$q->id}",
            ));
            $row = [];
            if ($i > 0) {
                $row[] = InlineKeyboardButton::make('⬆️', callback_data: "rfqup:{$q->id}");
            }
            if ($i < $questions->count() - 1) {
                $row[] = InlineKeyboardButton::make('⬇️', callback_data: "rfqdn:{$q->id}");
            }
            $row[] = InlineKeyboardButton::make('🗑', callback_data: "rfqdelask:{$q->id}", style: Ui::DESTRUCTIVE);
            $kb->addRow(...$row);
        }
        if ($questions->count() < ResellerApplications::MAX_QUESTIONS) {
            $kb->addRow(InlineKeyboardButton::make('➕ افزودن سؤال', callback_data: 'rfqnew', style: Ui::PRIMARY));
        }
        if ($questions->where('is_active', true)->isNotEmpty()) {
            $kb->addRow(InlineKeyboardButton::make('👁 پیش‌نمایش فرم', callback_data: 'rfqprev'));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rappset'));

        $active = $questions->where('is_active', true)->count();
        $context->bot->editMessageText(
            text: Ui::screen('📝 فرم درخواست نمایندگی',
                $active === 0
                    ? 'هیچ سؤالی روشن نیست؛ درخواست با یک دکمه و بدون سؤال ثبت می‌شود.'
                    : Ui::field('❓', 'سؤال‌های روشن', Num::persian((string) $active).' از '.Num::persian((string) $questions->count())),
                '',
                '🟢 پرسیده می‌شود · ⚪️ خاموش. روی هر سؤال بزنید تا متن، گزینه‌ها، الزامی بودن یا روشن/خاموش بودنش را عوض کنید.',
                '💡 «روزی چند فروش» برای کسی که گفته اولین بار است، خودبه‌خود پرسیده نمی‌شود.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** What an applicant is asked, in order. */
    public function preview(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        $lines = [];
        foreach (ResellerApplications::activeQuestions($context->tenant) as $i => $q) {
            $lines[] = Ui::field('❓', 'سؤال '.Num::persian((string) ($i + 1)), (string) $q->label.($q->is_required ? '' : ' (اختیاری)'));
            if ($q->type === ResellerApplicationQuestion::CHOICE) {
                $lines[] = '   🔘 '.implode(' · ', $q->choices());
            } elseif ($q->type === ResellerApplicationQuestion::PHONE) {
                $lines[] = '   📱 با دکمهٔ اشتراک شماره (اگر شماره‌اش را دارید، پرسیده نمی‌شود)';
            }
            $lines[] = '';
        }
        $lines[] = 'بعد از این سؤال‌ها متقاضی پاسخ‌هایش را می‌بیند و «✅ ارسال درخواست» را می‌زند.';

        $context->bot->editMessageText(
            text: Ui::clip(Ui::screen('👁 متقاضی این را می‌بیند', ...$lines), 4000),
            reply_markup: $this->backTo('rform', '🔙 بازگشت'),
        );
        $context->bot->answerCallbackQuery();
    }

    // ── adding one ──────────────────────────────────────────────────────────────────────────

    public function add(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (ResellerApplications::questions($context->tenant)->count() >= ResellerApplications::MAX_QUESTIONS) {
            $context->bot->answerCallbackQuery(text: 'بیشتر از '.Num::persian((string) ResellerApplications::MAX_QUESTIONS).' سؤال برای یک فرم زیاد است.', show_alert: true);

            return;
        }

        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], [self::WIZARD => []])]);
        $this->ask($context, $admin->fresh() ?? $admin, 'rfqlabel',
            "📝 سؤال تازه\nچه چیزی از متقاضی بپرسیم؟ خودِ سؤال را بفرستید — مثلاً «چند مشتری ثابت دارید؟»:", 1, 3, edit: true);
    }

    /** TextRouter `rfqlabel`. */
    public function saveLabel(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        $label = Ui::clean($value);
        if (mb_strlen($label) < 3) {
            $this->reask($context, $admin, 'rfqlabel', '❌ سؤال خیلی کوتاه است. کامل بنویسید:');

            return;
        }

        $this->remember($admin, ['label' => mb_substr($label, 0, 200)]);
        $this->wizard->disarm($admin->fresh() ?? $admin);

        $hasPhone = ResellerApplications::questions($context->tenant)->contains('type', ResellerApplicationQuestion::PHONE);
        $kb = InlineKeyboardMarkup::make();
        $lines = ['۲ از ۳ — جواب این سؤال چه شکلی است؟', ''];
        foreach (ResellerApplicationQuestion::TYPES as $type => $label) {
            if ($type === ResellerApplicationQuestion::PHONE && $hasPhone) {
                continue;
            }
            $kb->addRow(InlineKeyboardButton::make($label, callback_data: "rfqtype:{$type}"));
            $lines[] = $label.' — '.ResellerApplicationQuestion::TYPE_HINTS[$type];
        }
        $kb->addRow(InlineKeyboardButton::make('✖️ انصراف', callback_data: 'cancel'));

        $context->bot->sendMessage(text: Ui::screen('📝 نوع پاسخ', ...$lines), reply_markup: $kb);
    }

    /** `rfqtype:{type}`. */
    public function pickType(BotContext $context, string $type): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $wizard = $this->wizardOf($context->user());
        if (($wizard['label'] ?? null) === null || ! isset(ResellerApplicationQuestion::TYPES[$type])) {
            $this->expired($context);

            return;
        }
        if ($type === ResellerApplicationQuestion::PHONE
            && ResellerApplications::questions($context->tenant)->contains('type', ResellerApplicationQuestion::PHONE)) {
            $context->bot->answerCallbackQuery(text: 'فرم یک سؤال شماره تماس دارد؛ همان را روشن کنید.', show_alert: true);

            return;
        }

        $this->remember($context->user(), ['type' => $type, 'options' => []]);
        $type === ResellerApplicationQuestion::CHOICE
            ? $this->wizardOptions($context)
            : $this->askRequired($context);
    }

    /** The options of the question being added, accumulating one per message. Also `rfqwopts`. */
    public function wizardOptions(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $wizard = $this->wizardOf($context->user());
        if (($wizard['label'] ?? null) === null) {
            $this->expired($context);

            return;
        }

        $options = $this->optionsIn($wizard);
        $kb = InlineKeyboardMarkup::make();
        foreach ($options as $i => $option) {
            $kb->addRow(
                Ui::inert('🔘 '.Ui::label($option, 28)),
                InlineKeyboardButton::make('🗑', callback_data: "rfqwoptdel:{$i}", style: Ui::DESTRUCTIVE),
            );
        }
        if (count($options) < ResellerApplicationQuestion::MAX_OPTIONS) {
            $kb->addRow(InlineKeyboardButton::make('➕ افزودن گزینه', callback_data: 'rfqwoptadd'));
        }
        if (count($options) >= 2) {
            $kb->addRow(InlineKeyboardButton::make('✅ همین‌ها کافی است', callback_data: 'rfqwoptdone', style: Ui::CONFIRM));
        }
        $kb->addRow(InlineKeyboardButton::make('✖️ انصراف', callback_data: 'cancel'));

        $context->bot->editMessageText(
            text: Ui::screen('🔘 گزینه‌های «'.Ui::label((string) $wizard['label'], 24).'»',
                $options === [] ? 'هنوز گزینه‌ای ندارد. با «➕ افزودن گزینه» یکی‌یکی اضافه کنید.' : Ui::field('🔘', 'گزینه‌ها', Num::persian((string) count($options)).' تا'),
                '',
                'متقاضی روی یکی از این دکمه‌ها می‌زند. حداقل دو گزینه لازم است.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function askWizardOption(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $this->ask($context, $context->user(), 'rfqopt', "➕ گزینهٔ تازه\nمتن یک گزینه را بفرستید (فقط همان یکی):", edit: true);
    }

    /** TextRouter `rfqopt`. */
    public function saveWizardOption(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        $wizard = $this->wizardOf($admin);
        if (($wizard['label'] ?? null) === null) {
            $this->expired($context);

            return;
        }

        $options = $this->optionsIn($wizard);
        if ($refusal = $this->optionRefusal(Ui::clean($value), $options)) {
            $this->reask($context, $admin, 'rfqopt', $refusal);

            return;
        }
        $options[] = Ui::clean($value);
        $this->remember($admin, ['options' => $options]);
        $this->wizard->disarm($admin->fresh() ?? $admin);

        $context->bot->sendMessage(
            text: '✅ گزینهٔ «'.Ui::label(Ui::clean($value), 30).'» اضافه شد.',
            reply_markup: $this->backTo('rfqwopts', '🔘 گزینه‌ها ('.Num::persian((string) count($options)).')'),
        );
    }

    /** `rfqwoptdel:{index}`. */
    public function dropWizardOption(BotContext $context, int $index): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $options = $this->optionsIn($this->wizardOf($context->user()));
        unset($options[$index]);
        $this->remember($context->user(), ['options' => array_values($options)]);
        $this->wizardOptions($context);
    }

    public function wizardOptionsDone(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (count($this->optionsIn($this->wizardOf($context->user()))) < 2) {
            $context->bot->answerCallbackQuery(text: 'حداقل دو گزینه لازم است.', show_alert: true);

            return;
        }

        $this->askRequired($context);
    }

    private function askRequired(BotContext $context): void
    {
        $context->bot->editMessageText(
            text: Ui::screen('❓ الزامی است؟',
                '۳ از ۳ — متقاضی باید حتماً جواب بدهد؟',
                '',
                '🔒 الزامی: بدون جواب، به سؤال بعد نمی‌رود.',
                '➖ اختیاری: دکمهٔ «⏭ رد شدن» کنارش هست.',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(
                    InlineKeyboardButton::make('🔒 الزامی', callback_data: 'rfqwreq:1'),
                    InlineKeyboardButton::make('➖ اختیاری', callback_data: 'rfqwreq:0'),
                )
                ->addRow(InlineKeyboardButton::make('✖️ انصراف', callback_data: 'cancel')),
        );
        $context->bot->answerCallbackQuery();
    }

    /** `rfqwreq:{0|1}` — the last step: the question is created. */
    public function create(BotContext $context, int $required): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $admin = $context->user();
        $wizard = $this->wizardOf($admin);
        $label = trim((string) ($wizard['label'] ?? ''));
        $type = (string) ($wizard['type'] ?? '');
        if ($label === '' || ! isset(ResellerApplicationQuestion::TYPES[$type])) {
            $this->expired($context);

            return;
        }
        $options = $type === ResellerApplicationQuestion::CHOICE ? $this->optionsIn($wizard) : null;
        if ($type === ResellerApplicationQuestion::CHOICE && count($options) < 2) {
            $this->wizardOptions($context);

            return;
        }

        $tenant = $context->tenant;
        ResellerApplicationQuestion::create([
            'tenant_id' => $tenant->id,
            'key' => null,
            'label' => $label,
            'type' => $type,
            'options' => $options,
            'is_required' => $required === 1,
            'is_active' => true,
            'sort_order' => (int) (ResellerApplications::questions($tenant)->max('sort_order') ?? 0) + 1,
        ]);
        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);

        $context->bot->answerCallbackQuery(text: 'سؤال اضافه شد ✅');
        $this->index($context);
    }

    // ── one question ────────────────────────────────────────────────────────────────────────

    public function detail(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $q = $this->question($context, $id);
        if (! $q) {
            return;
        }

        $lines = [
            Ui::field('❓', 'سؤال', (string) $q->label),
            Ui::field('🧩', 'نوع پاسخ', $q->typeLabel()),
            Ui::field('🔒', 'الزامی', $q->is_required ? 'بله' : 'خیر — «⏭ رد شدن» دارد'),
            Ui::field('📌', 'وضعیت', $q->is_active ? '🟢 پرسیده می‌شود' : '⚪️ خاموش'),
        ];
        if ($q->type === ResellerApplicationQuestion::CHOICE) {
            $lines[] = Ui::field('🔘', 'گزینه‌ها', implode(' · ', $q->choices()) ?: '⚠️ هیچ');
        }
        if ($q->key === 'experience') {
            $lines[] = '';
            $lines[] = '💡 اگر متقاضی «'.($q->choices()[ResellerApplications::SKIPS_DAILY] ?? 'گزینهٔ اول').'» را بزند، سؤال «روزی چند فروش» از او پرسیده نمی‌شود.';
        }

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✏️ متن سؤال', callback_data: "rfqedit:{$q->id}"))
            ->addRow(
                InlineKeyboardButton::make($q->is_required ? '➖ اختیاری کن' : '🔒 الزامی کن', callback_data: "rfqreq:{$q->id}"),
                InlineKeyboardButton::make($q->is_active ? '⚪️ خاموش کن' : '🟢 روشن کن', callback_data: "rfqon:{$q->id}"),
            );
        if ($q->type === ResellerApplicationQuestion::CHOICE) {
            $kb->addRow(InlineKeyboardButton::make('🔘 گزینه‌ها ('.Num::persian((string) count($q->choices())).')', callback_data: "rfqopts:{$q->id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🗑 حذف سؤال', callback_data: "rfqdelask:{$q->id}", style: Ui::DESTRUCTIVE))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rform'));

        $context->bot->editMessageText(text: Ui::screen('❓ '.Ui::label((string) $q->label, 28), ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function askLabel(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $q = $this->question($context, $id);
        if (! $q) {
            return;
        }

        $this->ask($context, $context->user(), "rfqset:{$q->id}", "✏️ متن سؤال\nمتن تازه را بفرستید:", edit: true);
    }

    /** TextRouter `rfqset` (KEYED_INT). */
    public function saveLabelEdit(BotContext $context, BotUser $admin, int $id, string $value): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        $q = ResellerApplicationQuestion::where('tenant_id', $context->tenant->id)->find($id);
        if (! $q) {
            $context->bot->sendMessage(text: 'این سؤال دیگر وجود ندارد.', reply_markup: $this->backTo('rform', '🔙 بازگشت'));

            return;
        }
        $label = Ui::clean($value);
        if (mb_strlen($label) < 3) {
            $this->reask($context, $admin, "rfqset:{$q->id}", '❌ سؤال خیلی کوتاه است. کامل بنویسید:');

            return;
        }

        // The key stays: a reworded built-in is still the question the skip rule is about.
        $q->update(['label' => mb_substr($label, 0, 200)]);
        $context->bot->sendMessage(text: '✅ متن سؤال عوض شد.', reply_markup: $this->backTo("rfq:{$q->id}", '🔙 بازگشت'));
    }

    public function toggleRequired(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $q = $this->question($context, $id);
        if (! $q) {
            return;
        }

        $q->update(['is_required' => ! $q->is_required]);
        $context->bot->answerCallbackQuery(text: $q->is_required ? 'الزامی شد 🔒' : 'اختیاری شد ➖');
        $this->detail($context, $id);
    }

    public function toggleActive(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $q = $this->question($context, $id);
        if (! $q) {
            return;
        }

        $q->update(['is_active' => ! $q->is_active]);
        $context->bot->answerCallbackQuery(text: $q->is_active ? 'روشن شد 🟢' : 'خاموش شد ⚪️');
        $this->detail($context, $id);
    }

    /** `rfqup:{id}` / `rfqdn:{id}` — swap with the neighbour. */
    public function move(BotContext $context, int $id, int $direction): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $questions = ResellerApplications::questions($context->tenant)->values();
        $at = $questions->search(fn (ResellerApplicationQuestion $q) => (int) $q->id === $id);
        $to = $at === false ? false : $at + $direction;
        if ($at === false || $to < 0 || $to >= $questions->count()) {
            $context->bot->answerCallbackQuery();
            $this->index($context);

            return;
        }

        // Renumbered whole, so equal or missing sort_orders from older rows cannot make a swap a no-op.
        $ordered = $questions->all();
        [$ordered[$at], $ordered[$to]] = [$ordered[$to], $ordered[$at]];
        foreach ($ordered as $i => $q) {
            if ((int) $q->sort_order !== $i + 1) {
                $q->update(['sort_order' => $i + 1]);
            }
        }

        $context->bot->answerCallbackQuery();
        $this->index($context);
    }

    // ── the options of an existing choice ───────────────────────────────────────────────────

    public function options(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $q = $this->question($context, $id);
        if (! $q || $q->type !== ResellerApplicationQuestion::CHOICE) {
            return;
        }

        $options = $q->choices();
        $kb = InlineKeyboardMarkup::make();
        foreach ($options as $i => $option) {
            $kb->addRow(
                Ui::inert('🔘 '.Ui::label($option, 28)),
                InlineKeyboardButton::make('🗑', callback_data: "rfqoptdel:{$q->id}:{$i}", style: Ui::DESTRUCTIVE),
            );
        }
        if (count($options) < ResellerApplicationQuestion::MAX_OPTIONS) {
            $kb->addRow(InlineKeyboardButton::make('➕ افزودن گزینه', callback_data: "rfqoptadd:{$q->id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "rfq:{$q->id}"));

        $lines = [Ui::field('🔘', 'گزینه‌ها', Num::persian((string) count($options)).' تا'), '', 'حداقل دو گزینه باید بماند.'];
        if ($q->key === 'experience') {
            $lines[] = '💡 گزینهٔ اول همان «اولین بار» است که «روزی چند فروش» را رد می‌کند.';
        }
        $context->bot->editMessageText(text: Ui::screen('🔘 گزینه‌های «'.Ui::label((string) $q->label, 24).'»', ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function askOption(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $q = $this->question($context, $id);
        if (! $q) {
            return;
        }

        $this->ask($context, $context->user(), "rfqoptput:{$q->id}", "➕ گزینهٔ تازه\nمتن یک گزینه را بفرستید (فقط همان یکی):", edit: true);
    }

    /** TextRouter `rfqoptput` (KEYED_INT). */
    public function saveOption(BotContext $context, BotUser $admin, int $id, string $value): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        $q = ResellerApplicationQuestion::where('tenant_id', $context->tenant->id)->find($id);
        if (! $q || $q->type !== ResellerApplicationQuestion::CHOICE) {
            $context->bot->sendMessage(text: 'این سؤال دیگر وجود ندارد.', reply_markup: $this->backTo('rform', '🔙 بازگشت'));

            return;
        }
        $options = $q->choices();
        if ($refusal = $this->optionRefusal(Ui::clean($value), $options)) {
            $this->reask($context, $admin, "rfqoptput:{$q->id}", $refusal);

            return;
        }

        $q->update(['options' => [...$options, Ui::clean($value)]]);
        $context->bot->sendMessage(text: '✅ گزینه اضافه شد.', reply_markup: $this->backTo("rfqopts:{$q->id}", '🔘 گزینه‌ها'));
    }

    /** `rfqoptdel:{id}:{index}`. */
    public function deleteOption(BotContext $context, int $id, int $index): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $q = $this->question($context, $id);
        if (! $q) {
            return;
        }
        $options = $q->choices();
        if (count($options) <= 2) {
            $context->bot->answerCallbackQuery(text: 'حداقل دو گزینه باید بماند؛ اول یکی اضافه کنید.', show_alert: true);

            return;
        }

        unset($options[$index]);
        $q->update(['options' => array_values($options)]);
        $context->bot->answerCallbackQuery(text: 'گزینه حذف شد 🗑');
        $this->options($context, $id);
    }

    // ── deleting one ────────────────────────────────────────────────────────────────────────

    public function confirmDelete(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $q = $this->question($context, $id);
        if (! $q) {
            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen('🗑 حذف سؤال',
                '«'.Ui::label((string) $q->label, 60).'» از فرم حذف شود؟',
                '',
                $q->key !== null
                    ? 'این از سؤال‌های آمادهٔ فرم است. اگر فقط نمی‌خواهید پرسیده شود، «⚪️ خاموش کن» بهتر است؛ حذف‌شده برنمی‌گردد.'
                    : 'جواب‌های درخواست‌های قبلی در پرونده‌هایشان می‌مانند.',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، حذف شود', callback_data: "rfqdelok:{$q->id}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "rfq:{$q->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $q = $this->question($context, $id);
        if (! $q) {
            return;
        }

        $q->delete();
        $context->bot->answerCallbackQuery(text: 'سؤال حذف شد 🗑');
        $this->index($context);
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────

    /** @param  list<string>  $options */
    private function optionRefusal(string $option, array $options): ?string
    {
        return match (true) {
            $option === '' || mb_strlen($option) > 60 => '❌ متن گزینه باید بین ۱ تا ۶۰ نویسه باشد:',
            in_array($option, $options, true) => '❌ این گزینه از قبل هست. یکی دیگر بفرستید:',
            count($options) >= ResellerApplicationQuestion::MAX_OPTIONS => '❌ بیشتر از '.Num::persian((string) ResellerApplicationQuestion::MAX_OPTIONS).' گزینه نمی‌شود.',
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $wizard
     * @return list<string>
     */
    private function optionsIn(array $wizard): array
    {
        return array_values(array_filter((array) ($wizard['options'] ?? []), fn ($o) => is_string($o) && $o !== ''));
    }

    /** @param  array<string, mixed>  $data */
    private function remember(BotUser $admin, array $data): void
    {
        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            self::WIZARD => array_merge($this->wizardOf($admin), $data),
        ])]);
    }

    /** @return array<string, mixed> */
    private function wizardOf(BotUser $admin): array
    {
        $wizard = $admin->meta[self::WIZARD] ?? null;

        return is_array($wizard) ? $wizard : [];
    }

    private function question(BotContext $context, int $id): ?ResellerApplicationQuestion
    {
        $q = ResellerApplicationQuestion::where('tenant_id', $context->tenant->id)->find($id);
        if (! $q) {
            $context->bot->answerCallbackQuery(text: 'این سؤال پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }

        return $q;
    }

    private function expired(BotContext $context): void
    {
        if ($context->bot->isCallbackQuery()) {
            $context->bot->answerCallbackQuery();
        }
        $context->bot->sendMessage(
            text: 'نشست ساخت سؤال منقضی شد. از «➕ افزودن سؤال» دوباره شروع کنید.',
            reply_markup: $this->backTo('rform', '🔙 بازگشت'),
        );
    }
}
