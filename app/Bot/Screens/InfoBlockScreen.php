<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\InfoBlock;
use App\Models\Plan;
use App\Support\Num;
use App\Support\PremiumEmoji;
use App\Support\Ui;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🗂 بلوک‌های اطلاعات» — typed cards (FAQ, tip, warning, description, perk) on a plan or a category.
 *
 * The collection shape every list in this bot has: a list with a ➕ add button always present and a
 * 🗑 per row; a three-step add wizard (type as a callback step, then the title, then the body — each
 * cancelable); a view per block with an edit for each field, ⬆️/⬇️ to reorder, and a two-tap delete.
 *
 * An OWNER is written «p» (plan) or «c» (category) plus its id wherever it has to ride in a step
 * token, so ❌ لغو can find its way back to the right list: `ibtitle:p:12` → `ibp:12`.
 *
 * Guards follow the owner's own card: a plan is `requireAdmin('catalog')` like PlanScreen, a
 * category `requireOwner('catalog')` like CategoryScreen — a reseller who cannot open a category
 * cannot edit its blocks by knowing a block id.
 */
class InfoBlockScreen extends BotScreen
{
    private const WIZARD = 'info_wizard';

    // ── the list ─────────────────────────────────────────────────────────────────────────────

    public function planList(BotContext $context, int $planId): void
    {
        $this->drawList($context, 'p', $planId);
    }

    public function categoryList(BotContext $context, int $categoryId): void
    {
        $this->drawList($context, 'c', $categoryId);
    }

    private function drawList(BotContext $context, string $kind, int $ownerId): void
    {
        if (! $this->guard($context, $kind)) {
            return;
        }
        $owner = $this->owner($context, $kind, $ownerId);
        if (! $owner) {
            $context->bot->answerCallbackQuery(text: 'این مورد پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $blocks = $owner->infoBlocks()->get();
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('➕ افزودن بلوک', callback_data: $this->newCallback($kind, (int) $owner->id), style: Ui::PRIMARY));
        foreach ($blocks as $block) {
            $kb->addRow(
                InlineKeyboardButton::make($block->emoji().' '.PremiumEmoji::truncate(Ui::clean(PremiumEmoji::strip((string) $block->title)), 40), callback_data: "ibv:{$block->id}"),
                InlineKeyboardButton::make('🗑', callback_data: "ibdelask:{$block->id}"),
            );
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: $this->ownerBack($kind, $owner)));

        $context->bot->editMessageText(
            text: '🗂 بلوک‌های اطلاعات «'.$this->ownerName($owner)."»\n".Ui::RULE."\n"
                .($blocks->isEmpty()
                    ? "هنوز بلوکی ندارد.\n\n"
                    : 'تعداد: '.Num::persian((string) $blocks->count()).' از '.Num::persian((string) InfoBlock::MAX_PER_OWNER)."\n\n")
                ."سؤال متداول، نکته، هشدار، توضیحات یا مزیت — هر کدام یک کارت جدا.\n"
                .($kind === 'p'
                    ? 'مشتری آن‌ها را روی پیش‌فاکتور همین پلن و در مینی‌اپ می‌بیند.'
                    : 'مشتری آن‌ها را روی پیش‌فاکتور همهٔ پلن‌های این دسته و در مینی‌اپ می‌بیند.'),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    // ── the add wizard ───────────────────────────────────────────────────────────────────────

    public function start(BotContext $context, string $kind, int $ownerId): void
    {
        if (! $this->guard($context, $kind)) {
            return;
        }
        $owner = $this->owner($context, $kind, $ownerId);
        if (! $owner) {
            $context->bot->answerCallbackQuery(text: 'این مورد پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        if ($owner->infoBlocks()->count() >= InfoBlock::MAX_PER_OWNER) {
            $context->bot->answerCallbackQuery(text: 'حداکثر '.Num::persian((string) InfoBlock::MAX_PER_OWNER).' بلوک؛ یکی را حذف کنید.', show_alert: true);

            return;
        }

        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], [
            'awaiting' => "ibtype:{$kind}:{$owner->id}",
            self::WIZARD => ['kind' => $kind, 'owner' => (int) $owner->id],
        ])]);

        $context->bot->editMessageText(
            text: "🆕 بلوک اطلاعات تازه (۱ از ۳)\nنوع بلوک را انتخاب کنید:",
            reply_markup: $this->typeKeyboard(fn (string $type) => "ibtype:{$type}"),
        );
        $context->bot->answerCallbackQuery();
    }

    public function pickType(BotContext $context, string $type): void
    {
        $user = $context->user();
        $w = $user->meta[self::WIZARD] ?? null;
        if (! is_array($w) || ! in_array($w['kind'] ?? null, ['p', 'c'], true)) {
            $context->bot->answerCallbackQuery(text: 'این مرحله دیگر معتبر نیست؛ از فهرست بلوک‌ها دوباره شروع کنید.', show_alert: true);

            return;
        }
        if (! $this->guard($context, $w['kind'])) {
            return;
        }
        if (! InfoBlock::isType($type)) {
            $context->bot->answerCallbackQuery(text: 'این نوع معتبر نیست.', show_alert: true);

            return;
        }

        $token = $w['kind'].':'.(int) $w['owner'];
        $user->update(['meta' => array_merge($user->meta ?? [], [
            'awaiting' => "ibtitle:{$token}",
            self::WIZARD => array_merge($w, ['type' => $type]),
        ])]);
        [$emoji, $label] = InfoBlock::TYPES[$type];
        $context->bot->editMessageText(
            text: "🆕 بلوک اطلاعات تازه (۲ از ۳) — {$emoji} {$label}\n"
                .($type === 'faq' ? 'متن سؤال را بفرستید:' : 'عنوان کوتاه بلوک را بفرستید:')."\n"
                .'(حداکثر '.Num::persian((string) InfoBlock::MAX_TITLE).' نویسه)',
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter 'ibtype' — typed where a button was expected: the type buttons again. */
    public function typedType(BotContext $context, BotUser $user, string $payload, string $text): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $user->telegram_id)) {
            return;
        }
        $this->wizard->arm($user, "ibtype:{$payload}");
        $context->bot->sendMessage(
            text: 'نوع بلوک را با یکی از دکمه‌ها انتخاب کنید:',
            reply_markup: $this->typeKeyboard(fn (string $type) => "ibtype:{$type}"),
        );
    }

    /** TextRouter 'ibtitle' (KEYED_PREMIUM) — payload «p:12». */
    public function saveTitle(BotContext $context, BotUser $user, string $payload, string $text): void
    {
        $w = $this->bag($context, $user, $payload);
        if ($w === null) {
            return;
        }
        $title = trim($text);
        if ($title === '' || mb_strlen(PremiumEmoji::strip($title)) > InfoBlock::MAX_TITLE) {
            $this->reask($context, $user, "ibtitle:{$payload}", $title === ''
                ? '❌ عنوان خالی است. دوباره بفرستید:'
                : '❌ عنوان بلندتر از '.Num::persian((string) InfoBlock::MAX_TITLE).' نویسه است. کوتاه‌ترش کنید:');

            return;
        }

        $user->update(['meta' => array_merge($user->meta ?? [], [
            'awaiting' => "ibbody:{$payload}",
            self::WIZARD => array_merge($w, ['title' => $title]),
        ])]);
        $context->bot->sendMessage(
            text: '🆕 بلوک اطلاعات تازه (۳ از ۳)'."\n"
                .(($w['type'] ?? '') === 'faq' ? 'پاسخ این سؤال را بفرستید:' : 'متن بلوک را بفرستید:')."\n"
                .'(می‌توانید چند خط بنویسید؛ حداکثر '.Num::persian((string) InfoBlock::MAX_BODY).' نویسه)',
            reply_markup: $this->cancelRow(false),
        );
    }

    /** TextRouter 'ibbody' (KEYED_PREMIUM) — the last step; writes the block. */
    public function saveBody(BotContext $context, BotUser $user, string $payload, string $text): void
    {
        $w = $this->bag($context, $user, $payload);
        if ($w === null) {
            return;
        }
        $body = trim($text);
        if ($body === '' || mb_strlen(PremiumEmoji::strip($body)) > InfoBlock::MAX_BODY) {
            $this->reask($context, $user, "ibbody:{$payload}", $body === ''
                ? '❌ متن خالی است. دوباره بفرستید:'
                : '❌ متن بلندتر از '.Num::persian((string) InfoBlock::MAX_BODY).' نویسه است. کوتاه‌ترش کنید:');

            return;
        }
        // A torn bag (a step answered after the wizard was restarted elsewhere): refuse, do not guess.
        if (! InfoBlock::isType((string) ($w['type'] ?? '')) || trim((string) ($w['title'] ?? '')) === '') {
            $this->finish($user);
            $context->bot->sendMessage(text: 'اطلاعات این بلوک کامل نیست، پس ساخته نشد. از فهرست بلوک‌ها دوباره شروع کنید.', reply_markup: $this->backTo($this->listCallback($w['kind'], (int) $w['owner'])));

            return;
        }

        $owner = $this->owner($context, $w['kind'], (int) $w['owner']);
        if (! $owner) {
            $this->finish($user);
            $context->bot->sendMessage(text: 'این مورد دیگر وجود ندارد؛ بلوک ساخته نشد.', reply_markup: $this->backTo('admin:vpn'));

            return;
        }
        if ($owner->infoBlocks()->count() >= InfoBlock::MAX_PER_OWNER) {
            $this->finish($user);
            $context->bot->sendMessage(text: 'به سقف بلوک‌ها رسیده است؛ یکی را حذف کنید.', reply_markup: $this->backTo($this->listCallback($w['kind'], (int) $owner->id)));

            return;
        }

        $block = InfoBlock::create([
            'tenant_id' => $context->tenant->id,
            $w['kind'] === 'p' ? 'plan_id' : 'category_id' => $owner->id,
            'type' => $w['type'],
            'title' => $w['title'],
            'body' => $body,
            'sort_order' => 1 + (int) $owner->infoBlocks()->max('sort_order'),
        ]);
        $this->finish($user);

        $context->bot->sendMessage(
            text: "✅ بلوک ساخته شد.\n".Ui::RULE."\n".$this->preview($block),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('➕ بلوک دیگر', callback_data: $this->newCallback($w['kind'], (int) $owner->id)))
                ->addRow(InlineKeyboardButton::make('🗂 فهرست بلوک‌ها', callback_data: $this->listCallback($w['kind'], (int) $owner->id))),
        );
    }

    // ── one block ────────────────────────────────────────────────────────────────────────────

    public function view(BotContext $context, int $blockId): void
    {
        $block = $this->block($context, $blockId);
        if (! $block) {
            $context->bot->answerCallbackQuery(text: 'این بلوک پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        if (! $this->guard($context, $this->kindOf($block))) {
            return;
        }

        [$pos, $total] = $this->position($block);
        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('🏷 نوع', callback_data: "ibet:{$block->id}"),
                InlineKeyboardButton::make('✏️ عنوان', callback_data: "ibetitle:{$block->id}"),
                InlineKeyboardButton::make('✏️ متن', callback_data: "ibebody:{$block->id}"),
            );
        $moves = array_values(array_filter([
            $pos > 1 ? InlineKeyboardButton::make('⬆️ بالاتر', callback_data: "ibup:{$block->id}") : null,
            $pos < $total ? InlineKeyboardButton::make('⬇️ پایین‌تر', callback_data: "ibdown:{$block->id}") : null,
        ]));
        if ($moves !== []) {
            $kb->addRow(...$moves);
        }
        $kb->addRow(InlineKeyboardButton::make('🗑 حذف', callback_data: "ibdelask:{$block->id}", style: Ui::DESTRUCTIVE))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: $this->listFor($block)));

        // No parse mode: the seller's words are escaped by the outgoing normaliser and only their
        // premium-emoji tags render.
        $context->bot->editMessageText(
            text: $this->preview($block)."\n".Ui::RULE."\n"
                .'↕️ جایگاه: '.Num::persian((string) $pos).' از '.Num::persian((string) $total),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function askType(BotContext $context, int $blockId): void
    {
        $block = $this->block($context, $blockId);
        if (! $block) {
            $context->bot->answerCallbackQuery(text: 'این بلوک پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        if (! $this->guard($context, $this->kindOf($block))) {
            return;
        }
        $kb = $this->typeKeyboard(fn (string $type) => "ibsett:{$block->id}:{$type}", $block->type);
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "ibv:{$block->id}"));
        $context->bot->editMessageText(text: '🏷 نوع این بلوک را انتخاب کنید:', reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function setType(BotContext $context, int $blockId, string $type): void
    {
        $block = $this->block($context, $blockId);
        if (! $block || ! InfoBlock::isType($type)) {
            $context->bot->answerCallbackQuery(text: 'این گزینه دیگر معتبر نیست.', show_alert: true);

            return;
        }
        if (! $this->guard($context, $this->kindOf($block))) {
            return;
        }
        $block->update(['type' => $type]);
        $context->bot->answerCallbackQuery(text: 'ذخیره شد ✅');
        $this->view($context, $block->id);
    }

    public function askField(BotContext $context, string $field, int $blockId): void
    {
        $block = $this->block($context, $blockId);
        if (! $block) {
            $context->bot->answerCallbackQuery(text: 'این بلوک پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        if (! $this->guard($context, $this->kindOf($block))) {
            return;
        }
        $this->wizard->arm($context->user(), ($field === 'title' ? 'ibedtitle' : 'ibedbody').":{$block->id}");
        $context->bot->editMessageText(
            text: ($field === 'title'
                ? '✏️ عنوان تازه را بفرستید (حداکثر '.Num::persian((string) InfoBlock::MAX_TITLE).' نویسه):'
                : '✏️ متن تازه را بفرستید (حداکثر '.Num::persian((string) InfoBlock::MAX_BODY).' نویسه، چندخطی مجاز است):')
                ."\n\nفعلاً:\n".($field === 'title' ? $block->title : $block->body),
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter 'ibedtitle' / 'ibedbody' (KEYED_PREMIUM) — payload is the block id. */
    public function saveTitleEdit(BotContext $context, BotUser $user, string $payload, string $text): void
    {
        $this->saveEdit($context, $user, (int) $payload, 'title', $text);
    }

    public function saveBodyEdit(BotContext $context, BotUser $user, string $payload, string $text): void
    {
        $this->saveEdit($context, $user, (int) $payload, 'body', $text);
    }

    private function saveEdit(BotContext $context, BotUser $user, int $blockId, string $field, string $text): void
    {
        $block = $this->block($context, $blockId);
        if (! $block || ! $this->answeredAs($context, $user, $this->kindOf($block))) {
            return;
        }
        $value = trim($text);
        $max = $field === 'title' ? InfoBlock::MAX_TITLE : InfoBlock::MAX_BODY;
        $state = ($field === 'title' ? 'ibedtitle' : 'ibedbody').":{$block->id}";
        if ($value === '') {
            $this->reask($context, $user, $state, '❌ خالی است. دوباره بفرستید:');

            return;
        }
        if (mb_strlen(PremiumEmoji::strip($value)) > $max) {
            $this->reask($context, $user, $state, '❌ بلندتر از '.Num::persian((string) $max).' نویسه است. کوتاه‌ترش کنید:');

            return;
        }

        $block->update([$field => $value]);
        $context->bot->sendMessage(
            text: "✅ ذخیره شد.\n".Ui::RULE."\n".$this->preview($block->fresh()),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "ibv:{$block->id}")),
        );
    }

    public function move(BotContext $context, int $blockId, string $direction): void
    {
        $block = $this->block($context, $blockId);
        if (! $block) {
            $context->bot->answerCallbackQuery(text: 'این بلوک پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        if (! $this->guard($context, $this->kindOf($block))) {
            return;
        }

        // Renumber first so a swap always has two distinct numbers to trade, then swap with the
        // neighbour — the same two moves PlanOrder makes for plans.
        $siblings = $this->siblings($block);
        DB::transaction(function () use ($siblings, $block, $direction): void {
            foreach ($siblings->values() as $i => $sibling) {
                if ((int) $sibling->sort_order !== $i + 1) {
                    $sibling->update(['sort_order' => $i + 1]);
                }
            }
            $index = $siblings->search(fn (InfoBlock $b) => (int) $b->id === (int) $block->id);
            $other = $siblings->get($direction === 'up' ? $index - 1 : $index + 1);
            if ($index === false || ! $other) {
                return;
            }
            $mine = $siblings->get($index);
            [$a, $b] = [(int) $mine->sort_order, (int) $other->sort_order];
            $mine->update(['sort_order' => $b]);
            $other->update(['sort_order' => $a]);
        });

        $context->bot->answerCallbackQuery();
        $this->view($context, $block->id);
    }

    public function confirmDelete(BotContext $context, int $blockId): void
    {
        $block = $this->block($context, $blockId);
        if (! $block) {
            $context->bot->answerCallbackQuery(text: 'این بلوک پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        if (! $this->guard($context, $this->kindOf($block))) {
            return;
        }
        $context->bot->editMessageText(
            text: "⚠️ این بلوک حذف شود؟\n".Ui::RULE."\n".$this->preview($block),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "ibdel:{$block->id}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "ibv:{$block->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, int $blockId): void
    {
        $block = $this->block($context, $blockId);
        if (! $block) {
            $context->bot->answerCallbackQuery(text: 'این بلوک پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $kind = $this->kindOf($block);
        if (! $this->guard($context, $kind)) {
            return;
        }
        $ownerId = (int) ($block->plan_id ?? $block->category_id);
        $block->delete();
        $context->bot->answerCallbackQuery(text: 'حذف شد 🗑');
        $this->drawList($context, $kind, $ownerId);
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────────────

    /** @param  callable(string): string  $callback */
    private function typeKeyboard(callable $callback, ?string $current = null): InlineKeyboardMarkup
    {
        $kb = InlineKeyboardMarkup::make();
        foreach (array_chunk(array_keys(InfoBlock::TYPES), 2) as $pair) {
            $kb->addRow(...array_map(fn (string $type) => InlineKeyboardButton::make(
                ($current === $type ? '✅ ' : '').InfoBlock::TYPES[$type][0].' '.InfoBlock::TYPES[$type][1],
                callback_data: $callback($type),
            ), $pair));
        }
        if ($current === null) {
            $kb->addRow(InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel'));
        }

        return $kb;
    }

    private function preview(InfoBlock $block): string
    {
        return $block->emoji().' '.$block->typeLabel()."\n\n"
            .'🏷 '.$block->title."\n"
            .$block->body;
    }

    /** The wizard bag, if this step's payload still names it — null (and silence) otherwise. */
    private function bag(BotContext $context, BotUser $user, string $payload): ?array
    {
        [$kind, $id] = array_pad(explode(':', $payload, 2), 2, '');
        if (! in_array($kind, ['p', 'c'], true) || ! ctype_digit($id) || ! $this->answeredAs($context, $user, $kind)) {
            return null;
        }
        $w = $user->meta[self::WIZARD] ?? null;
        if (! is_array($w) || ($w['kind'] ?? null) !== $kind || (int) ($w['owner'] ?? 0) !== (int) $id) {
            $context->bot->sendMessage(text: 'این مرحله دیگر معتبر نیست؛ از فهرست بلوک‌ها دوباره شروع کنید.', reply_markup: $this->backTo($this->listCallback($kind, (int) $id)));

            return null;
        }

        return $w;
    }

    private function finish(BotUser $user): void
    {
        $meta = $user->fresh()?->meta ?? $user->meta ?? [];
        unset($meta[self::WIZARD]);
        $meta['awaiting'] = null;
        $user->update(['meta' => $meta]);
    }

    private function guard(BotContext $context, string $kind): bool
    {
        return $kind === 'c'
            ? $this->requireOwner($context, 'catalog')
            : $this->requireAdmin($context, 'catalog');
    }

    private function answeredAs(BotContext $context, BotUser $user, string $kind): bool
    {
        return $kind === 'c'
            ? $this->answeredByOwner($context, $user, 'catalog')
            : $this->answeredByAdmin($context, $user, 'catalog');
    }

    private function owner(BotContext $context, string $kind, int $id): Plan|Category|null
    {
        return $kind === 'p'
            ? $context->tenant->plans()->find($id)
            : ($kind === 'c' ? $context->tenant->categories()->find($id) : null);
    }

    private function block(BotContext $context, int $id): ?InfoBlock
    {
        return InfoBlock::where('tenant_id', $context->tenant->id)->find($id);
    }

    private function kindOf(InfoBlock $block): string
    {
        return $block->plan_id !== null ? 'p' : 'c';
    }

    /** @return Collection<int,InfoBlock> */
    private function siblings(InfoBlock $block)
    {
        return InfoBlock::where('tenant_id', $block->tenant_id)
            ->when($block->plan_id !== null,
                fn ($q) => $q->where('plan_id', $block->plan_id),
                fn ($q) => $q->where('category_id', $block->category_id))
            ->orderBy('sort_order')->orderBy('id')->get();
    }

    /** @return array{0:int,1:int} 1-based position and the count */
    private function position(InfoBlock $block): array
    {
        $siblings = $this->siblings($block);
        $index = $siblings->search(fn (InfoBlock $b) => (int) $b->id === (int) $block->id);

        return [$index === false ? 1 : $index + 1, $siblings->count()];
    }

    /** Spelled out per kind, so every callback is a literal the UI-integrity scan can check. */
    private function newCallback(string $kind, int $ownerId): string
    {
        return $kind === 'p' ? "ibpnew:{$ownerId}" : "ibcnew:{$ownerId}";
    }

    private function listCallback(string $kind, int $ownerId): string
    {
        return $kind === 'p' ? "ibp:{$ownerId}" : "ibc:{$ownerId}";
    }

    private function listFor(InfoBlock $block): string
    {
        return $this->listCallback($this->kindOf($block), (int) ($block->plan_id ?? $block->category_id));
    }

    private function ownerBack(string $kind, Plan|Category $owner): string
    {
        if ($owner instanceof Category) {
            return "acat:{$owner->id}";
        }

        return $owner->is_manual ? "manualmore:{$owner->id}" : "aplan:{$owner->id}";
    }

    private function ownerName(Plan|Category $owner): string
    {
        return Ui::label(trim((string) (($owner instanceof Category ? ($owner->icon ?? '').' ' : '').$owner->name)), 30);
    }
}
