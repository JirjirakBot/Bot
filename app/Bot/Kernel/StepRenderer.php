<?php

namespace App\Bot\Kernel;

use App\Models\BotUser;
use App\Support\Num;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Drawing one step of a wizard: the prompt, its progress marker, and the controls under it.
 *
 * WizardState deliberately stops at the state — it knows the trail and the armed step but touches no
 * Nutgram. This is the other half, and it is the piece 17 of the remaining domains were waiting on:
 * a wizard-bearing screen cannot leave BotHandlers while the only way to ask a question is a static
 * `self::askStep()` on the class it is trying to leave.
 *
 * ── Why a service and not a trait ────────────────────────────────────────────────────────────
 *
 * askStep() was already the single place a prompt got its «(۴ از ۶)» marker and its cancel row, which
 * is exactly why it is worth injecting rather than copying: a wizard cannot ship half its steps
 * numbered and half not, and a retry prompt cannot quietly lose the back button the question had.
 * Those are properties of the whole bot, so they belong in one object every screen can hold.
 *
 * BotHandlers keeps `askStep`/`stepKeyboard`/`stepPrompt` as shims over this, so the ~130 existing
 * call sites are unchanged and the two implementations cannot drift apart.
 */
final class StepRenderer
{
    public function __construct(private readonly WizardState $wizard) {}

    /**
     * Ask the SAME step again after a rejected answer.
     *
     * Deliberately not ask(): that pushes onto the step trail, and a rejected answer is not progress.
     * Re-asking through ask() would make «back» walk the admin through every failed attempt, so a
     * wizard where somebody mistyped a number four times has four «back» presses of nothing between
     * them and the previous question.
     *
     * A fresh message rather than an edit, because the rejection has to be visibly NEW — an edit in
     * place looks, on a phone, exactly like nothing happening.
     */
    /**
     * A shortcut answer a step offers above back/cancel — keyed by the STEP, not passed per call, so
     * «◀️ مرحله قبل» and a rejected answer's retry show it too. Passing it to ask() alone lost
     * «🎲 کد تصادفی» the moment the admin went back or mistyped.
     *
     * @var array<string, list<array{0:string,1:string}>>
     */
    public const SHORTCUTS = [
        'disccode' => [['🎲 کد تصادفی', 'discrandom']],
    ];

    /**
     * The common answers of a typed step, one tap each, several to a row. Part of the renderer and not of
     * the screen that asks, so they are still there on «◀️ مرحله قبل» and after a refused answer.
     *
     * @var array<string, list<list<array{0:string,1:string}>>>
     */
    public const CHOICES = [
        'cbname' => [[['✨ نام خودکار', 'cbq:name']]],
        'cbmin' => [[['⏭ بدون حداقل', 'cbq:min']]],
        'cbcap' => [[['⏭ بدون سقف', 'cbq:cap']]],
        'cbstart' => [[['⚡️ همین حالا', 'cbq:start']]],
        'cbend' => [[['♾ بدون پایان', 'cbq:end']]],
        'panelname' => [[['⏭ همین نام پیشنهادی', 'panelnamedef']]],
        'planname' => [[['✨ نام خودکار از روی حجم', 'planq:name:auto']]],
        'plandur' => [
            [['۳۰ روز', 'planq:dur:30'], ['۶۰ روز', 'planq:dur:60'], ['۹۰ روز', 'planq:dur:90']],
            [['⏱ ساعتی', 'planunit:h'], ['♾ بدون انقضا', 'planunit:n']],
        ],
        'plangb' => [
            [['۱۰', 'planq:gb:10'], ['۲۰', 'planq:gb:20'], ['۳۰', 'planq:gb:30'], ['۵۰', 'planq:gb:50'], ['۱۰۰', 'planq:gb:100']],
            [['♾ نامحدود', 'planq:gb:0']],
        ],
        'planiplimit' => [
            [['۱', 'planq:ip:1'], ['۲', 'planq:ip:2'], ['۳', 'planq:ip:3'], ['۵', 'planq:ip:5']],
            [['♾ بدون محدودیت', 'planq:ip:0']],
        ],
    ];

    public function reask(Nutgram $bot, BotUser $user, string $state, string $message): void
    {
        $this->wizard->arm($user, $state);
        $bot->sendMessage(text: $message, reply_markup: $this->keyboardFor($user));
    }

    /**
     * Ask for one step: arm the state, remember the question, render it.
     *
     * The trail stores each step's prompt TEXT alongside its state, which is what makes «back»
     * possible without a registry of every prompt in the bot — the question was already composed
     * here, so keeping a copy costs a few hundred bytes of meta and lets a step be replayed verbatim
     * without any handler knowing it is being replayed.
     *
     * `awaiting` and `step_trail` go in ONE update: two writes would let an interleaved read see a
     * step armed with no trail behind it, and the trail is what decides whether «back» is offered.
     */
    public function ask(
        Nutgram $bot,
        BotUser $user,
        string $state,
        string $prompt,
        int $step = 0,
        int $total = 0,
        bool $edit = false,
        ?string $parseMode = null,
        array $extraRows = [],
    ): void {
        $trail = $this->wizard->push($user->meta['step_trail'] ?? [], $state, $prompt, $step, $total, $parseMode);

        $user->update(['meta' => array_merge($user->meta ?? [], [
            'awaiting' => $state,
            'step_trail' => $trail,
        ])]);

        $text = $this->prompt($prompt, $step, $total);
        $keyboard = $this->keyboard(count($trail) > 1, $state, $extraRows);

        if ($edit) {
            $bot->editMessageText(text: $text, reply_markup: $keyboard, parse_mode: $parseMode);
            $bot->answerCallbackQuery();

            return;
        }

        $bot->sendMessage(text: $text, reply_markup: $keyboard, parse_mode: $parseMode);
    }

    /**
     * Re-draw a step already on the trail, exactly as it was first asked.
     *
     * Both «back» and «I'll keep going» after a cancel confirmation need this, and they used to
     * compose the prompt, the digits and the keyboard separately — so a change to one path silently
     * left the other rendering an older shape of the same question.
     *
     * @param  array{s:string,p:string,n?:int,t?:int,m?:string}  $entry
     */
    public function replay(Nutgram $bot, array $entry, int $trailCount): void
    {
        $bot->editMessageText(
            text: $this->prompt((string) $entry['p'], (int) ($entry['n'] ?? 0), (int) ($entry['t'] ?? 0)),
            reply_markup: $this->keyboard($trailCount > 1, (string) ($entry['s'] ?? '')),
            parse_mode: $entry['m'] ?? null,
        );
        $bot->answerCallbackQuery();
    }

    /** Compose a prompt with its progress marker, in Persian digits. */
    public function prompt(string $prompt, int $step, int $total): string
    {
        if ($step < 1 || $total < 2) {
            return $prompt;
        }

        return '('.Num::persian($step).' از '.Num::persian($total).")\n".$prompt;
    }

    /**
     * The keyboard under a wizard prompt.
     *
     * Until this existed, every one of the ~130 wizard prompts offered exactly one control: «❌ لغو»,
     * which threw away the whole wizard. With flows running to nine steps, one mistyped value at step
     * seven cost the admin all seven — so the only forgiving thing the UI could do was nothing.
     */
    public function keyboard(bool $hasBack, ?string $state = null, array $extraRows = []): InlineKeyboardMarkup
    {
        $kb = new InlineKeyboardMarkup;
        foreach (self::SHORTCUTS[$state ?? ''] ?? [] as [$label, $data]) {
            $kb->addRow(new InlineKeyboardButton($label, callback_data: $data));
        }
        foreach (self::CHOICES[$state ?? ''] ?? [] as $row) {
            $kb->addRow(...array_map(fn (array $b) => new InlineKeyboardButton($b[0], callback_data: $b[1]), $row));
        }
        foreach ($extraRows as $row) {
            $kb->addRow(...$row);
        }

        if ($hasBack) {
            return $kb->addRow(
                new InlineKeyboardButton('◀️ مرحله قبل', callback_data: 'wizback'),
                new InlineKeyboardButton('❌ لغو', callback_data: 'cancel'),
            );
        }

        return $kb->addRow(new InlineKeyboardButton('❌ لغو', callback_data: 'cancel'));
    }

    /**
     * The step keyboard for where THIS user is standing.
     *
     * Used by the retry prompts: rejecting a value must not quietly cost the user their way back, so
     * «that isn't a number» carries the same controls the question did.
     *
     * «Back» is offered only when the trail describes where the user actually is. An abandoned wizard
     * leaves its trail in meta, and a single-question flow armed afterwards would otherwise show a
     * back button that walks into the middle of the conversation they walked away from.
     */
    public function keyboardFor(BotUser $user): InlineKeyboardMarkup
    {
        $trail = $this->wizard->trail($user);
        $current = end($trail) ?: null;
        $onTrail = is_array($current) && $current['s'] === $this->wizard->awaiting($user);

        return $this->keyboard($onTrail && count($trail) > 1, $this->wizard->awaiting($user));
    }

    /** A plain single-control cancel row, for the steps that keep no trail. */
    public function cancelOnly(): InlineKeyboardMarkup
    {
        return $this->keyboard(false);
    }
}
