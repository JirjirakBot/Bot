<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\Plan;
use App\Models\PlanField;
use App\Support\FormSecrets;
use App\Support\Num;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * The customer's side of «فرم سفارش» — the seller's questions, one per message, before the money.
 *
 * ── Why the answers are stored with their questions ─────────────────────────────────────────
 *
 * Each answer is kept as `{key, label, type, value}`, not as `key => value`. The label is a copy of
 * the question AS ASKED, because the seller may reword it, retype it or delete it tomorrow, and the
 * queue card has to keep showing what this customer was actually asked. A map keyed by `key` would
 * leave the card rendering today's wording over last week's answer — or, for a deleted field, an
 * answer with no question at all.
 *
 * ── Nothing is charged until every required question is answered ────────────────────────────
 *
 * The form runs BEFORE the invoice exists. A customer who walks away mid-form leaves no
 * order, no reservation and no charge. That is the trade this design makes: abandonment before payment, which costs
 * nobody anything, instead of a paid order nobody can finish.
 *
 * ── «🔙 قبلی» and what it must not do ───────────────────────────────────────────────────────
 *
 * Going back re-asks the previous question and DROPS the answers from there on, rather than keeping
 * them and overwriting. Keeping them looks harmless until a `choice` question's options have
 * changed underneath a half-finished form: the customer would carry forward an answer that is no
 * longer offered, and the seller would receive it.
 */
class ServiceFormScreen extends BotScreen
{
    /** Where a half-answered form lives. Cleared on cancel, on completion and by the wizard TTL. */
    public const STATE = 'service_form';

    /**
     * Take over the buy flow if this product asks anything. False means «nothing to ask».
     *
     * Called from `ManualSaleScreen::buy()` before any other question, so the seller's own questions
     * come first and the structural ones — how many, for whom — stay next to the price they change.
     */
    public function start(BotContext $context, Plan $plan): bool
    {
        $fields = $this->fieldsOf($plan);
        if ($fields === []) {
            return false;
        }

        $user = $context->user();
        $form = $this->formOf($user);

        // A form already completed for THIS product in this sitting is not asked again — the buy
        // path re-enters `buy()` after the last answer, and re-asking would be an infinite loop.
        if ((int) ($form['plan'] ?? 0) === (int) $plan->id && $this->isComplete($plan, $form)) {
            return false;
        }

        $user->update(['meta' => array_merge($user->meta ?? [], [
            self::STATE => ['plan' => (int) $plan->id, 'answers' => []],
        ])]);
        $user = $user->fresh() ?? $user;

        $this->askNext($context, $plan, edit: true);

        return true;
    }

    /**
     * Ask the first question that has no answer yet — or finish.
     *
     * Driven by «how many answers are stored» rather than by an index, so a field the seller added
     * while a customer was mid-form is asked rather than skipped, and a deleted one does not leave a
     * gap the form cannot get past.
     */
    private function askNext(BotContext $context, Plan $plan, bool $edit = false): void
    {
        $user = $context->user();
        $form = $this->formOf($user);
        $fields = $this->fieldsOf($plan);
        $answered = count($form['answers'] ?? []);

        if ($answered >= count($fields)) {
            $this->finish($context, $plan);

            return;
        }

        $field = $fields[$answered];
        $total = count($fields);
        $position = $answered + 1;

        $lines = [
            '('.Num::persian((string) $position).' از '.Num::persian((string) $total).')',
            '',
            '❓ '.(string) $field->label,
        ];
        if (($help = trim((string) $field->help)) !== '') {
            $lines[] = '💡 '.$help;
        }
        $lines[] = '';
        $lines[] = $this->hintFor($field);

        $kb = InlineKeyboardMarkup::make();
        if ($field->wantsChoice()) {
            foreach ($field->choices() as $i => $option) {
                $kb->addRow(InlineKeyboardButton::make($option, callback_data: "sfpick:{$plan->id}:{$i}"));
            }
        }
        // «خودم» — the answer the bot already holds. Most of these questions are about the buyer
        // themselves, and a customer retyping their own @username is the customer most likely to
        // mistype it: a wrong username is the single commonest reason a delivery fails.
        if (($mine = $this->ownAnswer($field, $user)) !== null) {
            $kb->addRow(InlineKeyboardButton::make(
                ($field->type === PlanField::PHONE ? '📱 ' : '👤 ').'خودم ('.$mine.')',
                callback_data: "sfme:{$plan->id}",
            ));
        }
        if (! $field->is_required) {
            $kb->addRow(InlineKeyboardButton::make('⏭ رد کردن این سؤال', callback_data: "sfskip:{$plan->id}"));
        }

        $row = [];
        if ($position > 1) {
            $row[] = InlineKeyboardButton::make('🔙 قبلی', callback_data: "sfback:{$plan->id}");
        }
        // Its own cancel, not a bare `buyproducts`: the shelf does not disarm a step, so a customer
        // who gave up and then typed anything at all would have it stored as their next answer and
        // be asked the question after it — a form that follows them around the shop.
        $row[] = InlineKeyboardButton::make('✖️ انصراف', callback_data: "sfcancel:{$plan->id}");
        $kb->addRow(...$row);

        // The armed state carries the plan, so a typed answer knows which product it belongs to
        // without a second lookup — and a message arriving after the customer wandered elsewhere
        // lands on this handler rather than on whatever was armed before.
        $this->wizard->arm($user->fresh() ?? $user, "sform:{$plan->id}");

        $text = Ui::screen('📝 '.Ui::label((string) $plan->name, 28), ...$lines);
        if ($edit) {
            $context->bot->editMessageText(text: $text, reply_markup: $kb);
            $context->bot->answerCallbackQuery();

            return;
        }
        $context->bot->sendMessage(text: $text, reply_markup: $kb);
    }

    /**
     * The line under a question that says what kind of answer it wants — «ایمیل را بفرستید:», the
     * bounds of a number. Public so the mini app's form prints the words the chat prints.
     */
    public function hintFor(PlanField $field): string
    {
        return match (true) {
            $field->wantsChoice() => 'یکی از گزینه‌ها را انتخاب کنید:',
            $field->wantsFile() => 'یک فایل یا عکس بفرستید:',
            $field->type === PlanField::NUMBER => $this->numberHint($field),
            $field->type === PlanField::PHONE => 'شمارهٔ تماس را بفرستید:',
            $field->type === PlanField::EMAIL => 'ایمیل را بفرستید:',
            $field->type === PlanField::USERNAME => 'نام کاربری تلگرام را بفرستید (مثل @username):',
            default => 'پاسخ را بفرستید:',
        };
    }

    private function numberHint(PlanField $field): string
    {
        return match (true) {
            $field->min_value !== null && $field->max_value !== null => 'عددی بین '.Num::persian((string) $field->min_value)
                .' و '.Num::persian((string) $field->max_value).' بفرستید:',
            $field->min_value !== null => 'عددی از '.Num::persian((string) $field->min_value).' به بالا بفرستید:',
            $field->max_value !== null => 'عددی تا '.Num::persian((string) $field->max_value).' بفرستید:',
            default => 'فقط عدد بفرستید:',
        };
    }

    // ── answering ───────────────────────────────────────────────────────────────────────────

    public function answer(BotContext $context, BotUser $user, string $payload, string $value): void
    {
        $plan = $this->sellable($context, (int) $payload);
        if (! $plan) {
            return;
        }

        $field = $this->current($plan, $user);
        if (! $field) {
            $this->askNext($context, $plan);

            return;
        }

        [$stored, $error] = $field->validate($value);
        if ($error !== null) {
            $context->bot->sendMessage(text: $error);
            $this->askNext($context, $plan);

            return;
        }

        $this->store($user, $field, (string) $stored);

        // The customer's own message still holds what they typed. Taken out of the chat, so it is
        // not sitting in their history (or on a shared phone) after the order is delivered.
        if ((string) $field->type === PlanField::SECRET && ($mid = $context->bot->message()?->message_id)) {
            try {
                $context->bot->deleteMessage(chat_id: (int) $user->telegram_id, message_id: $mid);
                $context->bot->sendMessage(text: '🔒 دریافت شد. برای امنیت، پیام شما از گفت‌وگو پاک شد.');
            } catch (Throwable) {
                $context->bot->sendMessage(text: '🔒 دریافت شد. برای امنیت، پیام خودتان را از گفت‌وگو پاک کنید.');
            }
        }

        $this->askNext($context, $plan);
    }

    /** A tapped option — the only way a `choice` is normally answered. */
    public function pick(BotContext $context, int $planId, int $index): void
    {
        $plan = $this->sellable($context, $planId);
        if (! $plan) {
            return;
        }

        $user = $context->user();
        $field = $this->current($plan, $user);
        $choices = $field?->choices() ?? [];

        if (! $field || ! isset($choices[$index])) {
            $context->bot->answerCallbackQuery(text: 'این گزینه دیگر در دسترس نیست.', show_alert: true);
            $this->askNext($context, $plan, edit: true);

            return;
        }

        $this->store($user, $field, $choices[$index]);
        $this->askNext($context, $plan, edit: true);
    }

    /**
     * «خودم» — answer this question from the customer's own Telegram profile.
     *
     * Validated through the field like any other answer rather than stored straight: a username on
     * file can have been changed, and a phone the shop collected years ago still has to come out in
     * the shape the seller reads. If it does not pass, the question is simply asked again.
     */
    public function useMine(BotContext $context, int $planId): void
    {
        $plan = $this->sellable($context, $planId);
        if (! $plan) {
            return;
        }

        $user = $context->user();
        $field = $this->current($plan, $user);
        $mine = $field ? $this->ownAnswer($field, $user) : null;

        if (! $field || $mine === null) {
            $context->bot->answerCallbackQuery(text: 'چیزی برای پر کردن پیدا نشد؛ خودتان بفرستید.', show_alert: true);
            $this->askNext($context, $plan, edit: true);

            return;
        }

        [$stored, $error] = $field->validate($mine);
        if ($error !== null) {
            $context->bot->answerCallbackQuery(text: 'این مورد قابل استفاده نیست؛ خودتان بفرستید.', show_alert: true);
            $this->askNext($context, $plan, edit: true);

            return;
        }

        $this->store($user, $field, (string) $stored);
        $this->askNext($context, $plan, edit: true);
    }

    /**
     * What this customer's own profile would answer, or null when it cannot answer at all.
     *
     * Null for every other type on purpose. The bot knows a name and a phone and a username, and
     * offering «خودم» on «شناسهٔ بازیکن؟» would fill a question with a first name.
     */
    public function ownAnswer(PlanField $field, BotUser $user): ?string
    {
        $value = match ((string) $field->type) {
            PlanField::USERNAME => trim((string) ($user->username ?? '')),
            PlanField::PHONE => trim((string) ($user->phone ?? '')),
            default => '',
        };

        if ($value === '') {
            return null;
        }

        return $field->type === PlanField::USERNAME ? '@'.ltrim($value, '@') : $value;
    }

    /**
     * «✖️ انصراف» — drop the half-answered form and go back to the shelf.
     *
     * Nothing to refund and nothing to release: no order exists yet, which is the whole point of
     * asking before the money. The `browse_at` mark set on `start()` is left alone, so the visit is
     * still one the nudge can follow up.
     */
    public function cancel(BotContext $context, int $planId): void
    {
        $user = $context->user();
        $this->clear($user);
        $this->wizard->arm($user->fresh() ?? $user, '');

        // Back to the category the product sits in, not the top of the shelf (productShelfBack).
        $plan = $context->source()->plans()->find($planId);
        $back = $plan ? app(BuyScreen::class)->productShelfBack($context, $plan) : 'buyproducts';
        if (str_starts_with($back, 'buypcat:')) {
            app(BuyScreen::class)->productsOf($context, (int) substr($back, 8));

            return;
        }
        app(BuyScreen::class)->products($context);
    }

    /** An optional question, left unanswered on purpose. */
    public function skip(BotContext $context, int $planId): void
    {
        $plan = $this->sellable($context, $planId);
        if (! $plan) {
            return;
        }

        $user = $context->user();
        $field = $this->current($plan, $user);
        if ($field && ! $field->is_required) {
            $this->store($user, $field, '');
        }

        $this->askNext($context, $plan, edit: true);
    }

    public function back(BotContext $context, int $planId): void
    {
        $plan = $this->sellable($context, $planId);
        if (! $plan) {
            return;
        }

        $user = $context->user();
        $form = $this->formOf($user);
        $answers = array_values((array) ($form['answers'] ?? []));
        array_pop($answers);

        $form['answers'] = $answers;
        $user->update(['meta' => array_merge($user->meta ?? [], [self::STATE => $form])]);

        $this->askNext($context, $plan, edit: true);
    }

    /**
     * A file answer, handed over by the bot's one document/photo entry point.
     *
     * Returns false unless this customer is standing on a FILE question of a form right now, so any
     * other upload falls through to whoever else is listening.
     */
    public function receiveDocument(BotContext $context): bool
    {
        $user = $context->user();
        $awaiting = (string) ($user->meta['awaiting'] ?? '');
        if (! str_starts_with($awaiting, 'sform:')) {
            return false;
        }

        $plan = Plan::where('tenant_id', $this->source($context)->id)->find((int) substr($awaiting, 6));
        $field = $plan ? $this->current($plan, $user) : null;
        if (! $plan || ! $field || ! $field->wantsFile()) {
            return false;
        }

        $message = $context->bot->message();
        $fileId = $message?->document?->file_id
            ?? (is_array($message?->photo) && $message->photo !== [] ? end($message->photo)->file_id : null);

        if (! is_string($fileId) || $fileId === '') {
            return false;
        }

        // The file NAME is stored beside the id: a `file_id` is unreadable, and the queue card has
        // to say what the seller is about to open. A photo has no name, so it is called one.
        $name = trim((string) ($message?->document?->file_name ?? '')) ?: 'عکس';
        $this->store($user, $field, $fileId, $name);
        $this->askNext($context, $plan);

        return true;
    }

    // ── finishing ───────────────────────────────────────────────────────────────────────────

    /**
     * Every question answered — hand the sale back to the buy path.
     *
     * `ManualSaleScreen::buy()` is re-entered rather than duplicated: it owns the daily cap, the
     * stock check, the quantity/recipient questions and the invoice, and a form that drew its own
     * invoice would be a second implementation of all five.
     */
    private function finish(BotContext $context, Plan $plan): void
    {
        $user = $context->user();
        $this->wizard->arm($user, '');

        app(ManualSaleScreen::class)->buy($context, $plan);
    }

    /**
     * The answers, ready to be stamped on an order — or an empty list.
     *
     * Read by the buy path at order creation. Returns nothing unless the stored form belongs to THIS
     * product, so a form the customer half-filled for something else cannot ride along on a
     * different sale.
     *
     * @return list<array{key:string, label:string, type:string, value:string, file_name?:string}>
     */
    public function answersFor(BotUser $user, Plan $plan): array
    {
        $form = $this->formOf($user);
        if ((int) ($form['plan'] ?? 0) !== (int) $plan->id) {
            return [];
        }

        $out = [];
        foreach ((array) ($form['answers'] ?? []) as $answer) {
            if (is_array($answer) && isset($answer['key'], $answer['label'])) {
                $out[] = $answer;
            }
        }

        return $out;
    }

    /** Drop the stored form once its order exists, so the next purchase starts clean. */
    public function clear(BotUser $user): void
    {
        $meta = $user->meta ?? [];
        unset($meta[self::STATE]);
        $user->update(['meta' => $meta]);
    }

    // ── shared ──────────────────────────────────────────────────────────────────────────────

    /**
     * The questions of this product, as a list.
     *
     * A `choice` with fewer than two options is DROPPED rather than asked: it is a half-built field
     * the seller has not finished, and asking it would show a customer a question with no way to
     * answer it. The admin screen warns about the same row.
     *
     * Read as the PLAN's owner's rows, across the tenant scope. A reseller's bot sells its parent's
     * catalogue (OfferCode::source), and PlanField is tenant-scoped: inside the reseller bot's
     * context a plain `where('plan_id')` answered nothing, so its customers were never asked the
     * parent's questions and the sale reached the parent with none of the answers it needs. The
     * questions belong to whoever owns the product, which is `plans.tenant_id`.
     *
     * @return list<PlanField>
     */
    public function fieldsOf(Plan $plan): array
    {
        return PlanField::acrossTenants()->where('tenant_id', $plan->tenant_id)->where('plan_id', $plan->id)
            ->orderBy('sort_order')->orderBy('id')->get()
            ->reject(fn (PlanField $field) => $field->type === PlanField::CHOICE && count($field->choices()) < 2)
            ->values()->all();
    }

    /** The question this customer is standing on. */
    private function current(Plan $plan, BotUser $user): ?PlanField
    {
        $fields = $this->fieldsOf($plan);
        $answered = count($this->formOf($user)['answers'] ?? []);

        return $fields[$answered] ?? null;
    }

    private function store(BotUser $user, PlanField $field, string $value, ?string $fileName = null): void
    {
        $form = $this->formOf($user);
        $answers = array_values((array) ($form['answers'] ?? []));

        $answers[] = $this->answerRow($field, $value, $fileName);

        $form['answers'] = $answers;
        $user->update(['meta' => array_merge($user->meta ?? [], [self::STATE => $form])]);
    }

    /**
     * One answer as it is stored on an order: the question as asked beside the value given.
     *
     * @return array{key:string, label:string, type:string, value:string, file_name?:string}
     */
    public function answerRow(PlanField $field, string $value, ?string $fileName = null): array
    {
        return array_filter([
            'key' => (string) $field->key,
            'label' => (string) $field->label,
            'type' => (string) $field->type,
            // Sealed here, the one door every answer passes through — the chat, the mini app, and the
            // half-filled form kept on the customer — so a secret is never at rest in plain text.
            'value' => (string) $field->type === PlanField::SECRET && $value !== '' ? FormSecrets::seal($value) : $value,
            'file_name' => $fileName,
        ], fn ($v) => $v !== null);
    }

    /**
     * A whole form answered at once — what the mini app submits — checked by each question's own rule.
     *
     * The chat asks one question at a time and PlanField::validate() judges each; this is the same
     * judgement over the lot, so a form cannot be passed in the app that the bot would have refused.
     * An optional question left blank is stored empty, exactly as «⏭ رد کردن» stores it; a required
     * one is refused with the field's own «چیزی نفرستادید» sentence. A FILE question cannot be
     * answered from text: optional ones are skipped, a required one is reported under `$needsBot`
     * so the caller can say the order has to be placed in the chat.
     *
     * @param  array<string,mixed>  $given  answers keyed by the question's `key`
     * @return array{answers: list<array{key:string, label:string, type:string, value:string, file_name?:string}>, errors: array<string,string>, needsBot: bool}
     */
    public function validatedAnswers(Plan $plan, array $given): array
    {
        $answers = [];
        $errors = [];
        $needsBot = false;

        foreach ($this->fieldsOf($plan) as $field) {
            $raw = $given[$field->key] ?? '';
            // Bounded before any rule runs: the longest legitimate answer is a textarea's thousand.
            $raw = is_scalar($raw) ? mb_substr(trim((string) $raw), 0, 2000) : '';

            if ($field->wantsFile()) {
                if ($field->is_required) {
                    $needsBot = true;
                } else {
                    $answers[] = $this->answerRow($field, '');
                }

                continue;
            }
            if ($raw === '' && ! $field->is_required) {
                $answers[] = $this->answerRow($field, '');

                continue;
            }

            [$stored, $error] = $field->validate($raw);
            if ($error !== null) {
                $errors[(string) $field->key] = ltrim(str_replace('❌', '', $error));

                continue;
            }
            $answers[] = $this->answerRow($field, (string) $stored);
        }

        return ['answers' => $answers, 'errors' => $errors, 'needsBot' => $needsBot];
    }

    /** @return array<string,mixed> */
    private function formOf(BotUser $user): array
    {
        $form = $user->meta[self::STATE] ?? null;

        return is_array($form) ? $form : [];
    }

    /** @param array<string,mixed> $form */
    private function isComplete(Plan $plan, array $form): bool
    {
        return count((array) ($form['answers'] ?? [])) >= count($this->fieldsOf($plan));
    }

    /**
     * The product, if this shop still sells it.
     *
     * Read through `source()` because a reseller's bot sells its parent's catalogue, and refused
     * politely rather than silently: a customer mid-form when the seller deactivates a product has
     * to be told, not left typing into nothing.
     */
    private function sellable(BotContext $context, int $planId): ?Plan
    {
        // The same questions the shelf asks (BuyScreen::product), not just «is it switched on»: the
        // `sf…:{planId}` taps end in a real order, and callback data is whatever the sender typed —
        // so a closed shop, a server plan or a reseller-only product was one forged button away.
        $plan = app(BuyScreen::class)->productFor($context, $planId);

        // A TAP is also held to the entry gates (invite-only, rules, phone), which answer the tap
        // themselves; a typed answer was armed by a tap that already passed them, and there is no
        // callback to answer.
        if ($plan && $context->bot->isCallbackQuery() && ! app(BuyScreen::class)->storeAdmitted($context, $planId)) {
            $this->wizard->arm($context->user(), '');

            return null;
        }

        if (! $plan) {
            $this->wizard->arm($context->user(), '');
            $context->bot->sendMessage(
                text: 'این محصول دیگر در دسترس نیست.',
                reply_markup: $this->backTo('buyproducts', '🔙 بازگشت'),
            );
        }

        return $plan;
    }
}
