<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\Reseller;
use App\Models\ResellerApplication;
use App\Models\ResellerApplicationQuestion;
use App\Support\BuyGate;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\ResellerApplications;
use App\Support\ResellerProgram;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Keyboard\KeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardRemove;
use Throwable;

/**
 * «🤝 درخواست نمایندگی» from the applicant's side: the intro, the shop's form one question at a time,
 * a review, and — once filed — where it stands and a way to talk to the owner about it.
 *
 * ── One question per message ────────────────────────────────────────────────────────────────
 *
 * Most questions are buttons: an applicant answers «سابقهٔ فروش دارید؟» with one tap, and the owner
 * reads the same three phrases on every application instead of thirty spellings of «نه». Typed answers
 * are the link and the note, each skippable. The phone question asks for Telegram's own contact
 * button and is skipped outright when the shop already has their number.
 *
 * The answers ride in `meta.resapp_wizard` until «✅ ارسال درخواست»: the question ids fixed when the
 * form started (so an owner editing the form meanwhile does not move the ground under somebody halfway
 * through it), the position, the trail of positions answered (for «🔙 سؤال قبل»), and the answers.
 */
class ResellerApplyScreen extends BotScreen
{
    public const WIZARD = 'resapp_wizard';

    /** The typed step every question arms — a typed answer, or a word typed at a button question. */
    public const STEP = 'rappans';

    /** The reply-keyboard words of the phone question. */
    private const SHARE = '📱 ارسال شمارهٔ من';

    private const SKIP = '⏭ رد شدن';

    private const QUIT = '❌ انصراف';

    // ── the intro, and where an application stands ──────────────────────────────────────────

    /**
     * «🤝 نمایندگی» for somebody who is not a reseller: the shop's intro, and either the button or why
     * there is none — a refusal that still stands, or a «🚪 شرط درخواست» they do not meet yet.
     */
    public function intro(BotContext $context, bool $edit = true): void
    {
        $tenant = $context->tenant;
        if (! ResellerApplications::open($tenant)) {
            if ($context->bot->isCallbackQuery()) {
                $context->bot->answerCallbackQuery(text: 'این بخش در حال حاضر غیرفعال است.', show_alert: true);
            }

            return;
        }

        $user = $context->user();
        if (! BuyGate::sharedPhone($context->bot, $tenant, $user, 'reseller')) {
            return;
        }
        // Somebody who already has a row (a pending application, a reseller) belongs on their own
        // screen — reached here from a stale «منقضی» or a double-tapped «✅ ارسال».
        if ($user->reseller !== null) {
            app(ResellerSelfScreen::class)->index($context);

            return;
        }
        $text = ResellerProgram::introText($tenant);
        $kb = InlineKeyboardMarkup::make();
        $last = ResellerApplications::latest($tenant, $user);

        if ($last?->blocksReapply()) {
            $text .= "\n\n".ResellerApplications::blockedText($last);
        } elseif ($why = ResellerApplications::ineligibility($tenant, $user)) {
            $text .= "\n\n🚪 ".$why;
        } else {
            $questions = ResellerApplications::activeQuestions($tenant)->count();
            if ($questions > 0) {
                $text .= "\n\n📝 پیش از ثبت، ".Num::persian((string) $questions).' سؤال کوتاه از شما پرسیده می‌شود.';
            }
            $kb->addRow(InlineKeyboardButton::make('📝 ثبت درخواست نمایندگی', callback_data: 'reseller:request', style: Ui::PRIMARY));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'menu:main'));

        $edit
            ? $context->bot->editMessageText(text: $text, reply_markup: $kb)
            : $context->bot->sendMessage(text: $text, reply_markup: $kb);
        if ($context->bot->isCallbackQuery()) {
            $context->bot->answerCallbackQuery();
        }
    }

    /** «⏳ در حال بررسی» — with the way to talk to the owner, and to take it back. */
    public function status(BotContext $context, Reseller $reseller): void
    {
        $app = ResellerApplications::forPendingReseller($reseller);
        $lines = ['⏳ درخواست نمایندگی شما در حال بررسی است.'];
        if ($app) {
            $lines[] = '🗓 ثبت: '.Jalali::date($app->created_at);
            $ticket = $app->ticket_id ? $app->ticket()->first() : null;
            // `pending` is what Ticket::post() writes when the SHOP spoke last.
            if ($ticket?->status === 'pending') {
                $lines[] = '';
                $lines[] = '💬 مدیر برای شما پیام گذاشته؛ «گفتگو با مدیر» را بزنید.';
            }
        }
        $lines[] = '';
        $lines[] = 'اگر توضیحی دارید یا مدیر سؤالی پرسیده، از «💬 گفتگو با مدیر» پیام بدهید.';

        $context->bot->editMessageText(
            text: implode("\n", $lines),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('💬 گفتگو با مدیر', callback_data: 'rappmsg', style: Ui::PRIMARY))
                ->addRow(InlineKeyboardButton::make('↩️ پس گرفتن درخواست', callback_data: 'rappwd'))
                ->addRow(InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:main')),
        );
        $context->bot->answerCallbackQuery();
    }

    /** «💬 گفتگو با مدیر» — the application's ticket, opened on first need. */
    public function chat(BotContext $context): void
    {
        $app = $this->pendingApplication($context);
        if (! $app) {
            $context->bot->answerCallbackQuery(text: 'درخواست در انتظاری ندارید.', show_alert: true);

            return;
        }

        $ticket = ResellerApplications::ticketFor($app);
        app(SupportScreen::class)->view($context, (int) $ticket->id);
    }

    public function confirmWithdraw(BotContext $context): void
    {
        if (! $this->pendingApplication($context)) {
            $context->bot->answerCallbackQuery(text: 'درخواست در انتظاری ندارید.', show_alert: true);

            return;
        }

        $context->bot->editMessageText(
            text: "↩️ درخواست نمایندگی را پس می‌گیرید؟\n\nدرخواست و گفتگوی آن بسته می‌شود. بعداً هر وقت خواستید می‌توانید دوباره درخواست بدهید.",
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، پس می‌گیرم', callback_data: 'rappwdok', style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('🔙 نه، بماند', callback_data: 'rapphome')),
        );
        $context->bot->answerCallbackQuery();
    }

    public function withdraw(BotContext $context): void
    {
        $app = $this->pendingApplication($context);
        if (! $app || ! ResellerApplications::withdraw($app)) {
            $context->bot->answerCallbackQuery(text: 'درخواست در انتظاری ندارید.', show_alert: true);

            return;
        }

        $context->forgetUser();
        $context->bot->answerCallbackQuery(text: 'درخواست پس گرفته شد.');
        $this->intro($context);
    }

    private function pendingApplication(BotContext $context): ?ResellerApplication
    {
        $reseller = $context->user()->reseller;

        return $reseller && $reseller->status === 'pending' && (int) $reseller->parent_tenant_id === (int) $context->tenant->id
            ? ResellerApplications::forPendingReseller($reseller)
            : null;
    }

    // ── the form ────────────────────────────────────────────────────────────────────────────

    /** «📝 ثبت درخواست نمایندگی». */
    public function start(BotContext $context): void
    {
        if (! $this->mayApply($context)) {
            return;
        }

        $ids = ResellerApplications::activeQuestions($context->tenant)->pluck('id')->map(fn ($id) => (int) $id)->all();

        // A shop with no questions files on the tap, as every shop did before there was a form.
        if ($ids === []) {
            $this->file($context, []);

            return;
        }

        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], [
            self::WIZARD => ['q_ids' => $ids, 'q_pos' => 0, 'q_trail' => [], 'answers' => []],
        ])]);
        $this->askCurrent($context, $user->fresh() ?? $user, edit: true);
    }

    /** A button answer: `rappopt:{pos}:{option}`. */
    public function pick(BotContext $context, int $pos, int $option): void
    {
        $user = $context->user();
        [$wizard, $question] = $this->current($context, $user, $pos);
        if ($question === null) {
            return;
        }

        $choice = ResellerApplications::choiceAt($question, $option);
        if ($choice === null) {
            $context->bot->answerCallbackQuery(text: ResellerApplications::OPTION_GONE, show_alert: true);

            return;
        }

        $this->advance($context, $user, $wizard, $question, $choice, $option, edit: true);
    }

    /** «⏭ رد شدن» on an optional question: `rappskip:{pos}`. */
    public function skip(BotContext $context, int $pos): void
    {
        $user = $context->user();
        [$wizard, $question] = $this->current($context, $user, $pos);
        if ($question === null) {
            return;
        }
        if ($question->is_required) {
            $context->bot->answerCallbackQuery(text: ResellerApplications::REQUIRED, show_alert: true);

            return;
        }

        $this->advance($context, $user, $wizard, $question, null, null, edit: true);
    }

    /** «🔙 سؤال قبل». */
    public function previous(BotContext $context): void
    {
        $user = $context->user();
        $wizard = $this->wizardOf($user);
        if ($wizard === null) {
            $this->expired($context);

            return;
        }
        if ($wizard['q_trail'] === []) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $wizard['q_pos'] = (int) array_pop($wizard['q_trail']);
        $this->remember($user, $wizard);
        $this->askCurrent($context, $user->fresh() ?? $user, edit: true);
    }

    /** «🔄 از اول» on the review. */
    public function restart(BotContext $context): void
    {
        $user = $context->user();
        $wizard = $this->wizardOf($user);
        if ($wizard === null) {
            $this->expired($context);

            return;
        }

        $wizard['q_pos'] = 0;
        $wizard['q_trail'] = [];
        $this->remember($user, $wizard);
        $this->askCurrent($context, $user->fresh() ?? $user, edit: true);
    }

    /**
     * TextRouter `rappans`: a typed answer — or, at a button question, a word that is not one.
     *
     * The phone question's reply keyboard also arrives here: «⏭ رد شدن» and «❌ انصراف» are typed by
     * the keyboard, not tapped, because Telegram cannot put an inline button beside a contact button.
     */
    public function answer(BotContext $context, BotUser $user, string $text): void
    {
        $wizard = $this->wizardOf($user);
        $question = $wizard ? $this->questionAt($context, $wizard, (int) $wizard['q_pos']) : null;
        if ($wizard === null || $question === null) {
            $this->wizard->clear($user);
            $context->bot->sendMessage(text: '⌛ فرم درخواست منقضی شده بود. دوباره «📝 ثبت درخواست نمایندگی» را بزنید.', reply_markup: ReplyKeyboardRemove::make(true));

            return;
        }

        if ($question->type === ResellerApplicationQuestion::PHONE) {
            if ($text === self::QUIT) {
                $this->wizard->clear($user);
                $context->bot->sendMessage(text: 'فرم درخواست لغو شد.', reply_markup: ReplyKeyboardRemove::make(true));
                $this->intro($context, edit: false);

                return;
            }
            if ($text === self::SKIP && ! $question->is_required) {
                $context->bot->sendMessage(text: '⏭ رد شد.', reply_markup: ReplyKeyboardRemove::make(true));
                $this->advance($context, $user, $wizard, $question, null, null, edit: false);

                return;
            }
            $this->reask($context, $user, self::STEP, 'لطفاً شماره را با دکمهٔ «'.self::SHARE.'» در پایین صفحه بفرستید.');

            return;
        }

        if ($question->type === ResellerApplicationQuestion::CHOICE) {
            $this->reask($context, $user, self::STEP, 'لطفاً یکی از دکمه‌های زیر سؤال را بزنید.');

            return;
        }

        $value = ResellerApplications::cleanAnswer($text);
        if ($value === '') {
            $this->reask($context, $user, self::STEP, '❌ جواب خالی است. دوباره بنویسید:');

            return;
        }

        $this->advance($context, $user, $wizard, $question, $value, null, edit: false);
    }

    /**
     * The applicant's own number, shared with Telegram's contact button while the phone question is up.
     *
     * Called from the bot's one onContact handler after it has checked the number is theirs and
     * stored it — so this only has to record the answer and move on. False when no phone question is
     * waiting, and the handler carries on as it always did.
     */
    public function contact(BotContext $context, BotUser $user, string $phone): bool
    {
        if (($user->meta['awaiting'] ?? null) !== self::STEP) {
            return false;
        }
        $wizard = $this->wizardOf($user);
        $question = $wizard ? $this->questionAt($context, $wizard, (int) $wizard['q_pos']) : null;
        if ($question === null || $question->type !== ResellerApplicationQuestion::PHONE) {
            return false;
        }

        $context->bot->sendMessage(text: '✅ شماره ثبت شد.', reply_markup: ReplyKeyboardRemove::make(true));
        $this->advance($context, $user->fresh() ?? $user, $wizard, $question, $phone, null, edit: false);

        return true;
    }

    /** «✅ ارسال درخواست» on the review. */
    public function send(BotContext $context): void
    {
        $user = $context->user();
        $wizard = $this->wizardOf($user);
        if ($wizard === null) {
            $this->expired($context);

            return;
        }
        if ((int) $wizard['q_pos'] < count($wizard['q_ids'])) {
            $this->askCurrent($context, $user, edit: true);

            return;
        }
        if (! $this->mayApply($context)) {
            return;
        }

        $this->file($context, $this->collected($wizard));
    }

    /** @param  list<array{key:?string, q:string, a:?string}>  $answers */
    private function file(BotContext $context, array $answers): void
    {
        $user = $context->user();
        $app = ResellerApplications::submit($context->tenant, $user, $answers);
        if ($app === null) {
            $context->bot->answerCallbackQuery(text: 'شما قبلاً درخواست داده‌اید.', show_alert: true);

            return;
        }

        $this->wizard->clear($user->fresh() ?? $user);
        $context->forgetUser();

        $context->bot->editMessageText(
            text: "✅ درخواست نمایندگی شما ثبت شد و به مدیر رسید.\n\nاگر مدیر سؤالی داشته باشد همین‌جا پیام می‌گیرید؛ شما هم هر وقت خواستید از «💬 گفتگو با مدیر» پیام بدهید.",
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('💬 گفتگو با مدیر', callback_data: 'rappmsg'))
                ->addRow(InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:main')),
        );
        $context->bot->answerCallbackQuery();

        // «⚡️ تأیید خودکار»: an applicant who meets every criterion is approved on the spot, and the
        // admins get «✅ تأیید خودکار» instead of a card to decide; otherwise the card lists what failed.
        ResellerApplications::afterFiled($context->bot, $app);
    }

    // ── the steps ───────────────────────────────────────────────────────────────────────────

    /**
     * Draw the question at the current position — or the review, once there are none left.
     *
     * A phone question is answered on the spot when the shop already has their number: asking for
     * something the shop holds is the kind of question that makes people abandon a form.
     */
    private function askCurrent(BotContext $context, BotUser $user, bool $edit): void
    {
        $wizard = $this->wizardOf($user);
        if ($wizard === null) {
            $this->expired($context);

            return;
        }

        $pos = (int) $wizard['q_pos'];
        if ($pos >= count($wizard['q_ids'])) {
            $this->review($context, $user, $wizard, $edit);

            return;
        }

        $question = $this->questionAt($context, $wizard, $pos);
        if ($question === null) {
            // Deleted or switched off by the owner while this form was open — passed over.
            $wizard['q_pos'] = $this->nextPos($context, $wizard, $pos);
            $this->remember($user, $wizard);
            $this->askCurrent($context, $user->fresh() ?? $user, $edit);

            return;
        }

        if ($question->type === ResellerApplicationQuestion::PHONE && $user->phone) {
            $this->advance($context, $user, $wizard, $question, (string) $user->phone, null, $edit);

            return;
        }

        $this->wizard->arm($user, self::STEP);
        $header = Ui::screen('🤝 فرم درخواست نمایندگی',
            'سؤال '.Num::persian((string) (count($wizard['q_trail']) + 1)).' از '.Num::persian((string) count($wizard['q_ids'])),
            '',
            (string) $question->label,
        );

        if ($question->type === ResellerApplicationQuestion::PHONE) {
            // A contact button only exists on the reply keyboard, which an inline-keyboard message
            // cannot carry — so the question is its own message, and the old one loses its buttons.
            if ($edit) {
                try {
                    $context->bot->editMessageText(text: '🤝 فرم درخواست نمایندگی — ادامه در پیام بعد 👇');
                } catch (Throwable $e) {
                    report($e);
                }
                $context->bot->answerCallbackQuery();
            }
            $keyboard = ReplyKeyboardMarkup::make(resize_keyboard: true, one_time_keyboard: true)
                ->addRow(KeyboardButton::make(self::SHARE, request_contact: true));
            if (! $question->is_required) {
                $keyboard->addRow(KeyboardButton::make(self::SKIP));
            }
            $keyboard->addRow(KeyboardButton::make(self::QUIT));
            $context->bot->sendMessage(text: $header."\n\n👇 با دکمهٔ «".self::SHARE.'» در پایین صفحه بفرستید.', reply_markup: $keyboard);

            return;
        }

        $kb = InlineKeyboardMarkup::make();
        if ($question->type === ResellerApplicationQuestion::CHOICE) {
            foreach ($question->choices() as $i => $choice) {
                $kb->addRow(InlineKeyboardButton::make($choice, callback_data: "rappopt:{$pos}:{$i}"));
            }
        } else {
            $header .= "\n\n✍️ جواب را بنویسید و بفرستید.";
        }
        if (! $question->is_required) {
            $kb->addRow(InlineKeyboardButton::make(self::SKIP, callback_data: "rappskip:{$pos}"));
        }
        $nav = [];
        if ($wizard['q_trail'] !== []) {
            $nav[] = InlineKeyboardButton::make('🔙 سؤال قبل', callback_data: 'rappprev');
        }
        $nav[] = InlineKeyboardButton::make(self::QUIT, callback_data: 'cancel');
        $kb->addRow(...$nav);

        if ($edit) {
            $context->bot->editMessageText(text: $header, reply_markup: $kb);
            $context->bot->answerCallbackQuery();
        } else {
            $context->bot->sendMessage(text: $header, reply_markup: $kb);
        }
    }

    /** @param  array{q_ids:list<int>, q_pos:int, q_trail:list<int>, answers:array<string, mixed>}  $wizard */
    private function review(BotContext $context, BotUser $user, array $wizard, bool $edit): void
    {
        $this->wizard->disarm($user);

        $lines = [];
        foreach ($this->collected($wizard) as $row) {
            $lines[] = '❓ '.$row['q'];
            $lines[] = '   ↳ '.($row['a'] ?? '—');
        }
        $text = Ui::screen('🤝 فرم درخواست نمایندگی', 'پاسخ‌های شما:', '', ...$lines)
            ."\n\nاگر درست است «✅ ارسال درخواست» را بزنید.";
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✅ ارسال درخواست', callback_data: 'rappsend', style: Ui::CONFIRM))
            ->addRow(
                InlineKeyboardButton::make('🔙 سؤال قبل', callback_data: 'rappprev'),
                InlineKeyboardButton::make('🔄 از اول', callback_data: 'rappredo'),
            )
            ->addRow(InlineKeyboardButton::make(self::QUIT, callback_data: 'cancel'));

        if ($edit) {
            $context->bot->editMessageText(text: Ui::clip($text, 4000), reply_markup: $kb);
            $context->bot->answerCallbackQuery();
        } else {
            $context->bot->sendMessage(text: Ui::clip($text, 4000), reply_markup: $kb);
        }
    }

    /**
     * Record an answer (null = skipped) and go to the next question that applies.
     *
     * @param  array{q_ids:list<int>, q_pos:int, q_trail:list<int>, answers:array<string, mixed>}  $wizard
     */
    private function advance(BotContext $context, BotUser $user, array $wizard, ResellerApplicationQuestion $question, ?string $answer, ?int $option, bool $edit): void
    {
        $pos = (int) $wizard['q_pos'];
        $wizard['answers'][(string) $question->id] = [
            'key' => $question->key,
            'q' => (string) $question->label,
            'a' => $answer,
            'o' => $option,
        ];
        $wizard['q_trail'][] = $pos;
        $wizard['q_pos'] = $this->nextPos($context, $wizard, $pos);
        $this->remember($user, $wizard);

        $this->askCurrent($context, $user->fresh() ?? $user, $edit);
    }

    /**
     * The position after `$from` that still applies.
     *
     * «روزی چند فروش دارید؟» is passed over for somebody who just said they have never sold — the
     * one rule between questions, found by key so it survives the owner rewording either.
     *
     * @param  array{q_ids:list<int>, q_pos:int, q_trail:list<int>, answers:array<string, mixed>}  $wizard
     */
    private function nextPos(BotContext $context, array $wizard, int $from): int
    {
        $pos = $from + 1;
        while ($pos < count($wizard['q_ids'])) {
            $question = $this->questionAt($context, $wizard, $pos);
            $skipped = $question === null
                || ResellerApplications::skipsQuestion($question, $wizard['answers']);
            if (! $skipped) {
                break;
            }
            $pos++;
        }

        return $pos;
    }

    /**
     * The answers in the order they were given, for the questions actually on the path taken.
     *
     * @param  array{q_ids:list<int>, q_pos:int, q_trail:list<int>, answers:array<string, mixed>}  $wizard
     * @return list<array{key:?string, q:string, a:?string}>
     */
    private function collected(array $wizard): array
    {
        $out = [];
        foreach ($wizard['q_trail'] as $pos) {
            $row = $wizard['answers'][(string) ($wizard['q_ids'][(int) $pos] ?? 0)] ?? null;
            if (is_array($row)) {
                $out[] = ['key' => $row['key'] ?? null, 'q' => (string) ($row['q'] ?? ''), 'a' => $row['a'] ?? null];
            }
        }

        return $out;
    }

    /**
     * The wizard and the question a tapped button belongs to — refused when the button is stale.
     *
     * @return array{0: array<string, mixed>|null, 1: ResellerApplicationQuestion|null}
     */
    private function current(BotContext $context, BotUser $user, int $pos): array
    {
        $wizard = $this->wizardOf($user);
        if ($wizard === null) {
            $this->expired($context);

            return [null, null];
        }
        if ((int) $wizard['q_pos'] !== $pos) {
            $context->bot->answerCallbackQuery(text: 'این دکمه مال سؤال دیگری است.');
            $this->askCurrent($context, $user, edit: true);

            return [null, null];
        }

        $question = $this->questionAt($context, $wizard, $pos);
        if ($question === null) {
            $this->askCurrent($context, $user, edit: true);
        }

        return [$wizard, $question];
    }

    /** @param  array<string, mixed>  $wizard */
    private function questionAt(BotContext $context, array $wizard, int $pos): ?ResellerApplicationQuestion
    {
        $id = (int) ($wizard['q_ids'][$pos] ?? 0);

        return $id > 0
            ? ResellerApplicationQuestion::where('tenant_id', $context->tenant->id)->where('is_active', true)->find($id)
            : null;
    }

    /** @return array{q_ids:list<int>, q_pos:int, q_trail:list<int>, answers:array<string, mixed>}|null */
    private function wizardOf(BotUser $user): ?array
    {
        $raw = $user->meta[self::WIZARD] ?? null;
        if (! is_array($raw) || ! is_array($raw['q_ids'] ?? null) || $raw['q_ids'] === []) {
            return null;
        }

        return [
            'q_ids' => array_values(array_map('intval', $raw['q_ids'])),
            'q_pos' => (int) ($raw['q_pos'] ?? 0),
            'q_trail' => array_values(array_map('intval', (array) ($raw['q_trail'] ?? []))),
            'answers' => is_array($raw['answers'] ?? null) ? $raw['answers'] : [],
        ];
    }

    /** @param  array<string, mixed>  $wizard */
    private function remember(BotUser $user, array $wizard): void
    {
        $user->update(['meta' => array_merge($user->meta ?? [], [self::WIZARD => $wizard])]);
    }

    private function expired(BotContext $context): void
    {
        if ($context->bot->isCallbackQuery()) {
            $context->bot->answerCallbackQuery(text: 'فرم درخواست منقضی شده بود؛ از اول شروع کنید.', show_alert: true);
        }
        $this->intro($context, edit: $context->bot->isCallbackQuery());
    }

    /** Every reason a tap on «ثبت درخواست» or «ارسال» may not go ahead, answered on the tap. */
    private function mayApply(BotContext $context): bool
    {
        $tenant = $context->tenant;
        $user = $context->user();

        if ($refusal = ResellerApplications::applyRefusal($tenant, $user)) {
            $context->bot->answerCallbackQuery(text: $refusal[1], show_alert: true);

            return false;
        }

        // «📱 احراز شماره» → درخواست نمایندگی: on the form's start and its send, so a button left in an
        // old message cannot file an application for somebody the shop never got a number from.
        return BuyGate::sharedPhone($context->bot, $tenant, $user, 'reseller');
    }
}
