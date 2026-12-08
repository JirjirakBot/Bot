<?php

namespace App\Bot\Screens\Concerns;

use App\Bot\Kernel\BotContext;
use App\Models\BotUser;
use App\Support\AdminNav;
use App\Support\BroadcastButton;
use App\Support\Num;
use App\Support\PremiumEmoji;
use App\Support\Ui;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🔘 دکمه‌های زیر پیام» — the list of glass buttons under a composed message, and the wizard that
 * adds one.
 *
 * Shared by the broadcast composer and the channel-post composer because they compose the same
 * thing: a draft in meta (`pending_broadcast` / `pending_post`) whose `button` key BroadcastDelivery
 * turns into the keyboard. The two used to carry one copy each of a one-button picker, and a list
 * editor duplicated twice is two editors that drift. What differs — the draft key, the callback
 * prefix, the word for the thing being sent and one line of explanation — is asked of the screen.
 *
 * ── The flow ────────────────────────────────────────────────────────────────────────────────
 *
 *   {p}button          the list: every button with 🗑 and its row switch, plus ➕ and «حذف همه»
 *   {p}btnadd          ➕ step 1 — the kind: one of the shop's own menus, or a link
 *   {p}btn:{id}        a menu picked → straight to placement
 *   {p}btnurl          a link → {p}btnlabel (text) → {p}btnurl (text) → placement
 *   {p}btnplace:{w}    placement: beside the last row (`same`) or a row of its own (`new`)
 *   {p}btnrm:{uid}     🗑 one button (by its id, never its position — see locate())
 *   {p}btnrow:{uid}    move one button between «beside the one before» and «own row»
 *   {p}btnclr:{uid}    🎨 the button's colour, one tap per step: none → blue → green → red → none
 *   {p}btnnone         🗑 all of them
 *
 * Placement is only asked when there is a choice to make: the first button, or one after a full
 * row, can only start a new row, and a question with one answer is a tap for nothing.
 *
 * The button being added waits in `meta['{p}btn_wizard']` until it is placed, so abandoning the
 * wizard anywhere leaves the list exactly as it was — and the generic cancel clears `*_wizard` by
 * convention.
 */
trait EditsDraftButtons
{
    /** The meta key of the draft these buttons belong to. */
    abstract protected function buttonDraftKey(): string;

    /** The callback prefix of this composer — `bc` or `cp`. */
    abstract protected function buttonPrefix(): string;

    /** What is being sent, as the screens say it — «پیام» or «پست». */
    abstract protected function buttonNoun(): string;

    /** One line on what a tap does, which is not the same in a private chat as under a channel post. */
    abstract protected function buttonIntro(): string;

    /**
     * The admin section that may edit these buttons. Both composers are «marketing»; the delivery
     * follow-up overrides it (settings for the shop default, catalog for a plan's own).
     */
    protected function buttonScope(BotContext $context): string
    {
        return 'marketing';
    }

    /**
     * Called after every change to the draft's buttons. A composer's draft is sent later and needs
     * nothing here; an editor whose «draft» is a window onto a saved setting writes it through.
     */
    protected function afterButtonsSaved(BotUser $admin): void {}

    /** The list's way out — back to whatever the draft is shown on. */
    protected function buttonBackLabel(): string
    {
        return '🔙 بازگشت';
    }

    // ── the list ────────────────────────────────────────────────────────

    /** «🔘 دکمه‌های زیر …» — every button so far, each removable, and ➕. */
    public function buttonMenu(BotContext $context): void
    {
        if (! $this->requireAdmin($context, $this->buttonScope($context))) {
            return;
        }
        $admin = $context->user();
        if ($this->buttonDraft($admin) === null) {
            $context->bot->answerCallbackQuery(text: $this->noDraftText(), show_alert: true);

            return;
        }

        $this->dropButtonWizard($admin);
        $this->drawList($context, $admin);
        $context->bot->answerCallbackQuery();
    }

    /** 🗑 one button. Nothing else moves: the rest keep their order and their rows. */
    public function removeButton(BotContext $context, string $ref): void
    {
        if (! $this->requireAdmin($context, $this->buttonScope($context))) {
            return;
        }
        $admin = $context->user();
        [$list, $index] = $this->locate($context, $admin, $ref);
        if ($index === null) {
            return;
        }

        array_splice($list, $index, 1);
        $this->saveButtons($admin, $list);
        $context->bot->answerCallbackQuery(text: 'دکمه حذف شد');
        $this->drawList($context, $admin);
    }

    /** Move a button between «کنار دکمهٔ قبلی» and «ردیف جدید». */
    public function toggleButtonRow(BotContext $context, string $ref): void
    {
        if (! $this->requireAdmin($context, $this->buttonScope($context))) {
            return;
        }
        $admin = $context->user();
        [$list, $index] = $this->locate($context, $admin, $ref);
        if ($index === null) {
            return;
        }
        if ($index < 1) {
            $context->bot->answerCallbackQuery(text: 'دکمهٔ اول همیشه ردیف خودش را دارد.', show_alert: true);

            return;
        }

        $join = empty($list[$index]['same_row']);
        if ($join && ! $this->rowHasRoomBefore($list, $index)) {
            $context->bot->answerCallbackQuery(text: 'ردیف قبلی پر است؛ هر ردیف حداکثر '.Num::persian(BroadcastButton::MAX_PER_ROW).' دکمه دارد.', show_alert: true);

            return;
        }

        if ($join) {
            $list[$index]['same_row'] = true;
        } else {
            unset($list[$index]['same_row']);
        }
        $this->saveButtons($admin, $list);
        $context->bot->answerCallbackQuery(text: $join ? 'کنار دکمهٔ قبلی قرار گرفت' : 'به ردیف جدید رفت');
        $this->drawList($context, $admin);
    }

    /**
     * 🎨 the next colour for one button — none → 🔵 → 🟢 → 🔴 → none.
     *
     * A cycle rather than a picker screen: four choices, one of them already showing on the 🎨 button
     * itself (it wears the colour it sets), so the admin taps until the list looks right without
     * leaving it. The same three styles a server button and a custom gateway have.
     */
    public function cycleButtonColor(BotContext $context, string $ref): void
    {
        if (! $this->requireAdmin($context, $this->buttonScope($context))) {
            return;
        }
        $admin = $context->user();
        [$list, $index] = $this->locate($context, $admin, $ref);
        if ($index === null) {
            return;
        }

        $order = array_keys(BroadcastButton::COLORS);
        $at = array_search((string) ($list[$index]['style'] ?? ''), $order, true);
        $next = $order[((int) $at + 1) % count($order)];
        if ($next === '') {
            unset($list[$index]['style']);
        } else {
            $list[$index]['style'] = $next;
        }
        $this->saveButtons($admin, $list);
        $context->bot->answerCallbackQuery(text: 'رنگ دکمه: '.BroadcastButton::COLORS[$next]);
        $this->drawList($context, $admin);
    }

    /**
     * The button a 🗑 / row tap was drawn for, by its id — never by where it sits now.
     *
     * A tap from an older copy of the list (the button already removed, or a pre-id message still
     * carrying a bare position) is refused and that message redrawn as the list is NOW, so the admin
     * is looking at something they can act on instead of a keyboard that lies.
     *
     * @return array{0: list<array<string, mixed>>, 1: int|null}
     */
    private function locate(BotContext $context, BotUser $admin, string $ref): array
    {
        if ($this->buttonDraft($admin) === null) {
            $context->bot->answerCallbackQuery(text: $this->noDraftText(), show_alert: true);

            return [[], null];
        }
        $list = $this->withIds($admin);
        foreach ($list as $i => $button) {
            if (($button['uid'] ?? null) === $ref) {
                return [$list, $i];
            }
        }

        $context->bot->answerCallbackQuery(text: 'این فهرست قدیمی بود و آن دکمه دیگر آن‌جا نیست؛ فهرست به‌روز شد.', show_alert: true);
        $this->drawList($context, $admin);

        return [$list, null];
    }

    /**
     * The draft's list with an id on every button, written back when one had to be given — a draft
     * composed before ids existed, or a button the model suggested.
     *
     * Written straight to the draft rather than through saveButtons(): handing out ids is not the
     * admin arranging anything.
     *
     * @return list<array<string, mixed>>
     */
    private function withIds(BotUser $admin): array
    {
        $key = $this->buttonDraftKey();
        $list = BroadcastButton::normalizeList($this->buttonDraft($admin)['button'] ?? null);
        $taken = array_values(array_filter(array_column($list, 'uid')));
        $changed = false;
        foreach ($list as $i => $button) {
            if (empty($button['uid'])) {
                $list[$i]['uid'] = $taken[] = BroadcastButton::uid($taken);
                $changed = true;
            }
        }
        if ($changed) {
            $meta = $admin->meta ?? [];
            $meta[$key]['button'] = BroadcastButton::forDraft($list);
            $admin->update(['meta' => $meta]);
        }

        return $list;
    }

    /** Draw the list into the message the tap came from. Answering the tap is the caller's. */
    private function drawList(BotContext $context, BotUser $admin): void
    {
        $this->withIds($admin);
        [$text, $kb] = $this->buttonListScreen($this->buttonDraft($admin) ?? []);
        $context->bot->editMessageText(text: $text, reply_markup: $kb);
    }

    /** 🗑 every button at once. */
    public function clearButton(BotContext $context): void
    {
        if (! $this->requireAdmin($context, $this->buttonScope($context))) {
            return;
        }
        $admin = $context->user();
        if ($this->buttonDraft($admin) === null) {
            $context->bot->answerCallbackQuery(text: $this->noDraftText(), show_alert: true);

            return;
        }
        $this->saveButtons($admin, []);
        $context->bot->answerCallbackQuery(text: 'همهٔ دکمه‌ها حذف شد');
        $this->buttonMenu($context);
    }

    // ── ➕ the add wizard ───────────────────────────────────────────────

    /**
     * ➕ step 1 — what the button does.
     *
     * The presets are the shop's OWN menu buttons, named the way the shop names them, so the tap
     * lands on the real buy/invite/wallet screen rather than on a copy of it. Only menus the seller
     * actually shows are offered — see BroadcastButton::offered().
     */
    public function askAddButton(BotContext $context): void
    {
        if (! $this->requireAdmin($context, $this->buttonScope($context))) {
            return;
        }
        $admin = $context->user();
        if (! $this->canAddButton($context, $admin)) {
            return;
        }
        $pfx = $this->buttonPrefix();

        $kb = InlineKeyboardMarkup::make();
        foreach (BroadcastButton::offered($context->tenant) as $id => $label) {
            $kb->addRow(InlineKeyboardButton::make($label, callback_data: "{$pfx}btn:{$id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔗 دکمه با لینک دلخواه', callback_data: "{$pfx}btnurl"))
            ->addRow(InlineKeyboardButton::make('❌ لغو', callback_data: "{$pfx}button"));

        $context->bot->editMessageText(
            text: Ui::screen('➕ افزودن دکمه',
                'این دکمه با زدنش کاربر را به کجا ببرد؟',
                '',
                'ℹ️ دکمه‌های منو، همان دکمه‌های منوی اصلی فروشگاه با همان نام‌ها هستند.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** One of the shop's own menu buttons → where it sits. */
    public function pickButton(BotContext $context, string $id): void
    {
        if (! $this->requireAdmin($context, $this->buttonScope($context))) {
            return;
        }
        $admin = $context->user();
        $offered = BroadcastButton::offered($context->tenant);
        if (! isset($offered[$id])) {
            $context->bot->answerCallbackQuery(text: 'این دکمه در این فروشگاه فعال نیست.', show_alert: true);

            return;
        }
        if (! $this->canAddButton($context, $admin)) {
            return;
        }

        $this->offerPlacement($context, $admin, ['kind' => 'menu', 'id' => $id, 'label' => $offered[$id]], edit: true);
    }

    /** Link button, step 1 of 2: its wording. */
    public function askButtonLabel(BotContext $context): void
    {
        if (! $this->requireAdmin($context, $this->buttonScope($context))) {
            return;
        }
        $admin = $context->user();
        if (! $this->canAddButton($context, $admin)) {
            return;
        }
        $pfx = $this->buttonPrefix();

        $admin->update(['meta' => array_merge($admin->meta ?? [], ["{$pfx}btn_wizard" => ['kind' => 'url']])]);
        $this->wizard->arm($admin, "{$pfx}btnlabel");
        $context->bot->editMessageText(
            text: "🔗 دکمه با لینک دلخواه (۱ از ۲)\n".Ui::RULE."\nمتن روی دکمه را بفرستید، مثلاً «📣 کانال ما»:",
            reply_markup: $this->stepKeyboard($admin),
        );
        $context->bot->answerCallbackQuery();
    }

    public function saveButtonLabel(BotContext $context, BotUser $admin, string $label): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $pfx = $this->buttonPrefix();
        if ($this->draftWentAway($context, $admin)) {
            return;
        }

        // Tag-safe, because this step is PREMIUM: an admin who typed one of their own premium emoji
        // has it converted to `<tg-emoji …>` markup before it reaches here, and mb_substr would cut
        // through it. Same reason as BroadcastButton::normalize().
        $label = PremiumEmoji::truncate(Ui::clean($label), BroadcastButton::MAX_LABEL);
        if ($label === '') {
            $this->wizard->arm($admin, "{$pfx}btnlabel");
            $context->bot->sendMessage(text: '❌ متن دکمه خالی بود. یک عبارت کوتاه بفرستید:', reply_markup: $this->stepKeyboard($admin));

            return;
        }

        $bag = array_merge((array) ($admin->meta["{$pfx}btn_wizard"] ?? []), ['kind' => 'url', 'label' => $label]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ["{$pfx}btn_wizard" => $bag])]);
        $this->wizard->arm($admin, "{$pfx}btnurl");
        $context->bot->sendMessage(
            text: "🔗 دکمه با لینک دلخواه (۲ از ۲)\n".Ui::RULE."\nآدرس مقصد را بفرستید (https://… یا @username کانال):",
            reply_markup: $this->stepKeyboard($admin->fresh() ?? $admin),
        );
    }

    public function saveButtonUrl(BotContext $context, BotUser $admin, string $raw): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $pfx = $this->buttonPrefix();
        if ($this->draftWentAway($context, $admin)) {
            return;
        }

        $url = BroadcastButton::url($raw);
        if ($url === null) {
            $this->wizard->arm($admin, "{$pfx}btnurl");
            $context->bot->sendMessage(
                // Telegram refuses a button whose URL it cannot parse, and it refuses it per
                // RECIPIENT — so a bad link does not fail once, it fails the whole broadcast one
                // undelivered message at a time. It is checked here instead.
                text: '❌ این آدرس معتبر نیست. یک لینک کامل مثل https://example.com یا @channel بفرستید:',
                reply_markup: $this->stepKeyboard($admin),
            );

            return;
        }

        // `{p}btn_label` is where the one-button picker kept the wording; an admin mid-wizard across
        // the deploy still has it there.
        $meta = $admin->meta ?? [];
        $label = (string) ($meta["{$pfx}btn_wizard"]['label'] ?? $meta["{$pfx}btn_label"] ?? '🔗 مشاهده');
        unset($meta["{$pfx}btn_label"]);
        $meta['awaiting'] = null;
        $admin->update(['meta' => $meta]);

        $this->offerPlacement($context, $admin->fresh() ?? $admin, ['kind' => 'url', 'label' => $label, 'url' => $url], edit: false);
    }

    /** The last step: beside the last row, or a row of its own. */
    public function placeButton(BotContext $context, string $where): void
    {
        if (! $this->requireAdmin($context, $this->buttonScope($context))) {
            return;
        }
        $admin = $context->user();
        $pfx = $this->buttonPrefix();
        $button = BroadcastButton::normalize($admin->meta["{$pfx}btn_wizard"]['button'] ?? null);
        if ($button === null || $this->buttonDraft($admin) === null) {
            $context->bot->answerCallbackQuery(text: 'این مرحله دیگر معتبر نیست؛ دکمه را دوباره اضافه کنید.', show_alert: true);

            return;
        }

        if (($why = $this->appendButton($admin, $button, $where === 'same')) !== null) {
            $context->bot->answerCallbackQuery(text: $why, show_alert: true);

            return;
        }
        $context->bot->answerCallbackQuery(text: 'دکمه اضافه شد ✅');
        $this->buttonMenu($context);
    }

    // ── internals ───────────────────────────────────────────────────────

    /**
     * Put the new button in, or first ask where — only when there is a real choice.
     *
     * `$edit` is whether there is a message of ours to redraw: a callback step has one, a typed
     * answer (the URL) does not.
     */
    private function offerPlacement(BotContext $context, BotUser $admin, array $button, bool $edit): void
    {
        $pfx = $this->buttonPrefix();

        // Asked before anything else, so a double tap on «🛒 خرید» — the second arriving before
        // Telegram has redrawn the picker — is refused rather than put under the message twice.
        if (($why = $this->refusal($admin, $button)) !== null) {
            if ($edit) {
                $context->bot->answerCallbackQuery(text: $why, show_alert: true);
                $this->drawList($context, $admin);
            } else {
                $this->withIds($admin);
                [$text, $kb] = $this->buttonListScreen($this->buttonDraft($admin) ?? []);
                $context->bot->sendMessage(text: "❌ {$why}\n\n".$text, reply_markup: $kb);
            }

            return;
        }

        $list = BroadcastButton::normalizeList($this->buttonDraft($admin)['button'] ?? null);
        $rows = BroadcastButton::rows($list);
        $last = $rows === [] ? [] : $rows[array_key_last($rows)];

        if ($last === [] || count($last) >= BroadcastButton::MAX_PER_ROW) {
            if (($why = $this->appendButton($admin, $button, false)) !== null) {
                $this->say($context, $edit, $why, $this->backToButtons());

                return;
            }
            if ($edit) {
                $context->bot->answerCallbackQuery(text: 'دکمه اضافه شد ✅');
                $this->buttonMenu($context);

                return;
            }
            [$text, $kb] = $this->buttonListScreen($this->buttonDraft($admin->fresh() ?? $admin) ?? []);
            $context->bot->sendMessage(text: '✅ دکمه «'.PremiumEmoji::strip((string) $button['label'])."» اضافه شد.\n\n".$text, reply_markup: $kb);

            return;
        }

        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'awaiting' => null,
            "{$pfx}btn_wizard" => ['button' => BroadcastButton::normalize($button)],
        ])]);

        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('↔️ کنار ردیف آخر', callback_data: "{$pfx}btnplace:same"),
                InlineKeyboardButton::make('⤵️ ردیف جدید', callback_data: "{$pfx}btnplace:new"),
            )
            ->addRow(InlineKeyboardButton::make('❌ لغو', callback_data: "{$pfx}button"));

        $this->say($context, $edit, Ui::screen('📐 جای دکمه',
            'دکمهٔ «'.PremiumEmoji::strip((string) $button['label']).'» کجا قرار بگیرد؟',
            '',
            'ردیف آخر: '.$this->rowText($last),
            '',
            'ℹ️ «کنار ردیف آخر» آن را در همان ردیف می‌گذارد (هر ردیف حداکثر '.Num::persian(BroadcastButton::MAX_PER_ROW).' دکمه)؛ «ردیف جدید» زیر بقیه.',
        ), $kb);
    }

    /** Why this button cannot be added to the draft right now, or null when it can. */
    private function refusal(BotUser $admin, array $button): ?string
    {
        $list = BroadcastButton::normalizeList($this->buttonDraft($admin)['button'] ?? null);
        if (count($list) >= BroadcastButton::MAX_BUTTONS) {
            return $this->fullText();
        }
        foreach ($list as $existing) {
            if (BroadcastButton::same($existing, $button)) {
                return 'دکمهٔ «'.PremiumEmoji::strip((string) ($existing['label'] ?? '')).'» همین حالا در فهرست هست؛ دوباره اضافه نشد.';
            }
        }

        return null;
    }

    /** Append one button, with an id of its own; the reason when it cannot be, else null. */
    private function appendButton(BotUser $admin, array $button, bool $sameRow): ?string
    {
        // Under the admin row's lock, re-read: two taps of the same preset processed side by side
        // each read the draft before the other wrote it, and both passed the check below.
        return DB::transaction(function () use ($admin, $button, $sameRow): ?string {
            $locked = BotUser::whereKey($admin->id)->lockForUpdate()->first();
            if ($locked !== null) {
                // The same instance throughout: the context holds it too, and a fresh copy written
                // here would be overwritten by the stale one the next screen saves.
                $admin->meta = $locked->meta;
            }
            if (($why = $this->refusal($admin, $button)) !== null) {
                return $why;
            }
            $button = BroadcastButton::normalize($button);
            if ($button === null) {
                return $this->fullText();
            }
            $list = $this->withIds($admin);
            $button['uid'] = BroadcastButton::uid(array_column($list, 'uid'));
            if ($sameRow) {
                $button['same_row'] = true;
            }
            $list[] = $button;
            $this->saveButtons($admin, $list);

            return null;
        });
    }

    /** The single writer for the draft's buttons. Also closes the add wizard. */
    private function saveButtons(BotUser $admin, array $list): void
    {
        $key = $this->buttonDraftKey();
        $meta = $admin->meta ?? [];
        if (! is_array($meta[$key] ?? null) || $meta[$key] === []) {
            return;
        }
        $meta[$key]['button'] = BroadcastButton::forDraft($list);
        // Marks the list as the admin's own arrangement.
        $meta[$key]['buttons_by_admin'] = $list !== [];
        unset($meta[$this->buttonPrefix().'btn_wizard']);
        $admin->update(['meta' => $meta]);
        $this->afterButtonsSaved($admin);
    }

    /**
     * The typed steps outlive the message they add to: the preview sits right above the wizard, and
     * «ارسال» or «❌ لغو» there ends the draft while `awaiting` still points here. A label or a link
     * typed after that has nothing to go under — say so and put the wizard down, rather than answer
     * «✅ اضافه شد» over an empty list.
     */
    private function draftWentAway(BotContext $context, BotUser $admin): bool
    {
        if ($this->buttonDraft($admin) !== null) {
            return false;
        }
        $this->dropButtonWizard($admin);
        $context->bot->sendMessage(text: $this->noDraftText(), reply_markup: AdminNav::toRoot());

        return true;
    }

    /** Leaving the wizard by any door — «❌ لغو», back, a stale tap — puts it down. */
    private function dropButtonWizard(BotUser $admin): void
    {
        $pfx = $this->buttonPrefix();
        $meta = $admin->meta ?? [];
        $armed = in_array($meta['awaiting'] ?? null, ["{$pfx}btnlabel", "{$pfx}btnurl"], true);
        if (! $armed && ! array_key_exists("{$pfx}btn_wizard", $meta)) {
            return;
        }
        unset($meta["{$pfx}btn_wizard"]);
        if ($armed) {
            $meta['awaiting'] = null;
        }
        $admin->update(['meta' => $meta]);
    }

    /**
     * The list screen for a draft.
     *
     * @return array{0:string, 1:InlineKeyboardMarkup}
     */
    private function buttonListScreen(array $p): array
    {
        $pfx = $this->buttonPrefix();
        $list = BroadcastButton::normalizeList($p['button'] ?? null);
        $full = count($list) >= BroadcastButton::MAX_BUTTONS;

        $kb = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(
            $full ? '➕ افزودن دکمه (سقف پر است)' : '➕ افزودن دکمه',
            callback_data: "{$pfx}btnadd",
            style: Ui::PRIMARY,
        ));

        foreach ($list as $i => $button) {
            $row = [
                InlineKeyboardButton::make('🗑 '.Num::persian($i + 1).'. '.$button['label'], callback_data: "{$pfx}btnrm:".($button['uid'] ?? $i)),
                // Wears the colour it sets, so the list itself shows what each button will look like.
                InlineKeyboardButton::make('🎨', callback_data: "{$pfx}btnclr:".($button['uid'] ?? $i), style: $button['style'] ?? null),
            ];
            if ($i > 0 && ! empty($button['same_row'])) {
                $row[] = InlineKeyboardButton::make('⤵️ ردیف جدید', callback_data: "{$pfx}btnrow:".($button['uid'] ?? $i));
            } elseif ($i > 0 && $this->rowHasRoomBefore($list, $i)) {
                $row[] = InlineKeyboardButton::make('⤴️ کنار قبلی', callback_data: "{$pfx}btnrow:".($button['uid'] ?? $i));
            }
            $kb->addRow(...$row);
        }

        if ($list !== []) {
            $kb->addRow(InlineKeyboardButton::make('🧹 حذف همهٔ دکمه‌ها', callback_data: "{$pfx}btnnone", style: Ui::DESTRUCTIVE));
        }
        $kb->addRow(InlineKeyboardButton::make($this->buttonBackLabel(), callback_data: "{$pfx}preview"));

        $lines = [$this->buttonIntro(), ''];
        $rows = BroadcastButton::rows($list);
        if ($rows === []) {
            $lines[] = 'هنوز دکمه‌ای اضافه نشده است.';
        } else {
            $lines[] = 'چیدمان فعلی:';
            foreach ($rows as $n => $row) {
                $lines[] = 'ردیف '.Num::persian($n + 1).': '.$this->rowText($row);
            }
        }
        $lines[] = '';
        $lines[] = 'ℹ️ حداکثر '.Num::persian(BroadcastButton::MAX_BUTTONS).' دکمه، هر ردیف حداکثر '
            .Num::persian(BroadcastButton::MAX_PER_ROW).' دکمه. «🗑» هر دکمه را حذف می‌کند، «🎨» رنگش را عوض می‌کند (بی‌رنگ، آبی، سبز، قرمز) و «⤴️/⤵️» ردیفش را.';

        return [Ui::screen('🔘 دکمه‌های زیر '.$this->buttonNoun(), ...$lines), $kb];
    }

    /** `[ 🛒 خرید ]  [ 📣 کانال ]` — a row as the admin reads it in plain text. */
    private function rowText(array $row): string
    {
        return implode('  ', array_map(function (array $b): string {
            $color = isset($b['style']) ? mb_substr(BroadcastButton::COLORS[$b['style']] ?? '', 0, 1).' ' : '';

            return '[ '.$color.PremiumEmoji::strip((string) $b['label']).' ]';
        }, $row));
    }

    /** Could the button at `$index` join the row the button before it sits in? */
    private function rowHasRoomBefore(array $list, int $index): bool
    {
        $size = 0;
        for ($i = 0; $i < $index; $i++) {
            $size = ($i > 0 && ! empty($list[$i]['same_row'])) ? $size + 1 : 1;
        }

        return $index > 0 && $size < BroadcastButton::MAX_PER_ROW;
    }

    /** Guard shared by every ➕ entry: a draft to add to, and room left in it. */
    private function canAddButton(BotContext $context, BotUser $admin): bool
    {
        $p = $this->buttonDraft($admin);
        if ($p === null) {
            $context->bot->answerCallbackQuery(text: $this->noDraftText(), show_alert: true);

            return false;
        }
        if (count(BroadcastButton::normalizeList($p['button'] ?? null)) >= BroadcastButton::MAX_BUTTONS) {
            $context->bot->answerCallbackQuery(text: $this->fullText(), show_alert: true);

            return false;
        }

        return true;
    }

    /** @return array<string, mixed>|null */
    private function buttonDraft(BotUser $admin): ?array
    {
        $p = $admin->meta[$this->buttonDraftKey()] ?? null;

        return is_array($p) && $p !== [] ? $p : null;
    }

    private function noDraftText(): string
    {
        return $this->buttonNoun() === 'پست' ? 'پستی برای ارسال نیست.' : 'پیامی برای ارسال نیست.';
    }

    private function fullText(): string
    {
        return 'سقف دکمه‌ها پر است ('.Num::persian(BroadcastButton::MAX_BUTTONS).' دکمه). یکی را حذف کنید تا جا باز شود.';
    }

    private function backToButtons(): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make('🔙 بازگشت', callback_data: $this->buttonPrefix().'button'),
        );
    }

    private function say(BotContext $context, bool $edit, string $text, InlineKeyboardMarkup $kb): void
    {
        if ($edit) {
            $context->bot->editMessageText(text: $text, reply_markup: $kb);
            $context->bot->answerCallbackQuery();

            return;
        }
        $context->bot->sendMessage(text: $text, reply_markup: $kb);
    }
}
