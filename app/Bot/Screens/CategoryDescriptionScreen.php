<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Plan;
use App\Support\Num;
use App\Support\ProductKind;
use App\Support\Ui;
use Illuminate\Database\Eloquent\Builder;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «📝 توضیح همهٔ پلن‌های این دسته» on a category's card — one description for every plan on the shelf.
 *
 * «قابلیت ویرایش توضیح برای کل پلن های یک دسته بندی رو اضافه کنید تا نیاز نباشه برای هر سرویس
 * جداگانه بنویسیم». A shelf of six plans that differ only in volume usually wants the same paragraph
 * on every invoice, and the only way to put it there was «📝 ویرایش توضیح» six times over.
 *
 * Storage and the typed-text rule are the plan card's own (PlanScreen::typedDescription), so a text
 * written here is indistinguishable from one typed into each card. Writing over six descriptions the
 * seller may have tuned by hand is not undoable from the bot, which is why both the write and the
 * clear stop at a confirmation that states the count — and why the audit row keeps what was replaced.
 *
 * Owner-only with the `catalog` scope, like every other control on the category card: a reseller's
 * bot never reaches this card, and an admin narrowed to support cannot reach it either.
 */
class CategoryDescriptionScreen extends BotScreen
{
    private const STALE = 'این دسته پیدا نشد؛ ممکن است حذف شده باشد.';

    /** «📝 توضیح همهٔ پلن‌ها» — say how many plans it reaches, then ask for the text. */
    public function askText(BotContext $context, int $categoryId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $category = $this->find($context, $categoryId);
        if (! $category) {
            $context->bot->answerCallbackQuery(text: self::STALE, show_alert: true);

            return;
        }

        $noun = self::noun($category);
        $count = $this->plans($context, $category)->count();
        if ($count === 0) {
            $context->bot->answerCallbackQuery(text: "این دسته هنوز {$noun}ی ندارد.", show_alert: true);

            return;
        }

        $user = $context->user();
        // A text half-written for another shelf must not ride into this one's confirmation.
        $user->update(['meta' => $this->wizard->withoutTransient($user->meta ?? [])]);

        $this->ask(
            $context,
            $user,
            "catdesced:{$category->id}",
            "📝 توضیح همهٔ {$noun}‌های «{$category->name}»\n\n"
                .'این متن روی '.Num::persian((string) $count)." {$noun} این دسته نوشته می‌شود (روی پیش‌فاکتور، پیش از مبلغ، به مشتری نشان داده می‌شود).\n"
                ."پیش از ذخیره یک بار دیگر تأیید می‌گیریم.\n\n"
                .'متن را بفرستید؛ می‌توانید چند خط بنویسید:',
            edit: true,
        );
    }

    /** The typed text — held in `catdesc_wizard` until the seller confirms the overwrite. */
    public function save(BotContext $context, BotUser $admin, int $categoryId, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, 'catalog')) {
            return;
        }

        $category = $this->find($context, $categoryId);
        if (! $category) {
            $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
            $context->bot->sendMessage(text: self::STALE, reply_markup: $this->backTo('admin:cats', '🔙 بازگشت'));

            return;
        }

        $noun = self::noun($category);
        $value = PlanScreen::typedDescription($text);
        // «-» clears a single plan's description; here clearing a whole shelf has its own confirmed
        // button, so a stray «-» is not allowed to become «wipe every plan» by the back door.
        if ($value === null) {
            $this->reask($context, $admin, "catdesced:{$category->id}",
                "متن خالی است. توضیح را بفرستید — برای پاک کردن توضیح همهٔ {$noun}‌ها از دکمهٔ «🗑 حذف توضیح همه» روی صفحهٔ دسته استفاده کنید:");

            return;
        }

        $plans = $this->plans($context, $category);
        $count = (clone $plans)->count();
        $replaced = (clone $plans)->whereNotNull('description')->where('description', '!=', '')->count();

        // The step is put down — what follows is a button, not more typing — but the text stays.
        $admin->update(['meta' => array_merge($this->wizard->withoutTransient($admin->meta ?? []), [
            'catdesc_wizard' => ['category' => $category->id, 'text' => $value],
        ])]);

        $context->bot->sendMessage(
            text: Ui::screen("⚠️ توضیح همهٔ {$noun}‌های «{$category->name}»",
                '📝 '.Ui::clip($value, 300),
                '',
                'این متن روی '.Num::persian((string) $count)." {$noun} نوشته می‌شود."
                    .($replaced > 0
                        ? ' توضیح فعلی '.Num::persian((string) $replaced)." {$noun} با آن جایگزین می‌شود و از ربات برنمی‌گردد."
                        : '')
                    // The preview above is clipped for the screen; the stored text is clipped too, and a
                    // seller who wrote past the limit should hear that their last lines are not kept.
                    .(PlanScreen::descriptionOverflows($text)
                        ? "\n✂️ متن بلندتر از ".Num::persian((string) PlanScreen::DESCRIPTION_MAX).' نویسه است؛ فقط '.Num::persian((string) PlanScreen::DESCRIPTION_MAX).' نویسهٔ اول ذخیره می‌شود.'
                        : ''),
                '',
                'مطمئنید؟',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make(
                    '✅ بله، روی '.Num::persian((string) $count)." {$noun} بنویس",
                    callback_data: "catdescok:{$category->id}",
                ))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "catdescno:{$category->id}")),
        );
    }

    /** «✅ بله، بنویس» — the write itself, from the text held since the typed step. */
    public function apply(BotContext $context, int $categoryId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $user = $context->user();
        $bag = $user->meta['catdesc_wizard'] ?? null;
        $mine = is_array($bag) && (int) ($bag['category'] ?? 0) === $categoryId;
        // Consumed only by the confirmation it belongs to. An old «✅ بله» for another shelf, still in
        // the chat, must not throw away the text the seller is about to confirm here — nor, through
        // withoutTransient(), whatever other wizard they are in the middle of.
        if ($mine) {
            $user->update(['meta' => $this->wizard->withoutTransient($user->meta ?? [])]);
        }

        $category = $this->find($context, $categoryId);
        if (! $category) {
            $context->bot->answerCallbackQuery(text: self::STALE, show_alert: true);

            return;
        }

        // The text must be the one typed for THIS shelf. An old confirmation left in the chat, or one
        // whose text was already written or discarded, carries nothing to write — asked again rather
        // than guessed at.
        $text = $mine ? PlanScreen::typedDescription((string) ($bag['text'] ?? '')) : null;
        if ($text === null) {
            $context->bot->answerCallbackQuery(text: 'این تأیید دیگر معتبر نیست؛ دوباره از «📝 توضیح همهٔ پلن‌ها» شروع کنید.', show_alert: true);
            app(CategoryScreen::class)->detail($context, $category->id);

            return;
        }

        $plans = $this->plans($context, $category);
        // What was there before, for the trail: the one way back from an overwrite the seller regrets.
        $previous = (clone $plans)->whereNotNull('description')->where('description', '!=', '')
            ->where('description', '!=', $text)->pluck('description', 'id')->all();
        $written = (clone $plans)->update(['description' => $text]);

        AuditLog::record($context->tenant->id, 'category.plans_description_set', (int) $context->bot->userId(), $category, array_filter([
            'plans' => $written,
            'description' => $text,
            'replaced' => $previous ?: null,
        ], fn ($v) => $v !== null));

        $noun = self::noun($category);
        $context->bot->editMessageText(
            text: '✅ توضیح روی '.Num::persian((string) $written)." {$noun} «{$category->name}» نوشته شد.",
            reply_markup: $this->backTo("acat:{$category->id}", '🔙 بازگشت'),
        );
        $context->bot->answerCallbackQuery(text: 'ذخیره شد');
    }

    /** «❌ انصراف» under the confirmation — drop the held text, nothing written, back to the card. */
    public function discard(BotContext $context, int $categoryId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $user = $context->user();
        $user->update(['meta' => $this->wizard->withoutTransient($user->meta ?? [])]);

        if (! $this->find($context, $categoryId)) {
            $context->bot->answerCallbackQuery(text: self::STALE, show_alert: true);

            return;
        }

        app(CategoryScreen::class)->detail($context, $categoryId);
    }

    /** «🗑 حذف توضیح همه» — the count first, because this empties every invoice paragraph on the shelf. */
    public function confirmClear(BotContext $context, int $categoryId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $category = $this->find($context, $categoryId);
        if (! $category) {
            $context->bot->answerCallbackQuery(text: self::STALE, show_alert: true);

            return;
        }

        $noun = self::noun($category);
        $described = $this->described($context, $category)->count();
        if ($described === 0) {
            $context->bot->answerCallbackQuery(text: "هیچ {$noun}ی در این دسته توضیح ندارد.", show_alert: true);

            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen("⚠️ حذف توضیح همهٔ {$noun}‌های «{$category->name}»",
                'توضیح '.Num::persian((string) $described)." {$noun} پاک می‌شود و از ربات برنمی‌گردد.",
                '',
                'مطمئنید؟',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، پاک کن', callback_data: "catdescclrok:{$category->id}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "acat:{$category->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    public function clear(BotContext $context, int $categoryId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $category = $this->find($context, $categoryId);
        if (! $category) {
            $context->bot->answerCallbackQuery(text: self::STALE, show_alert: true);

            return;
        }

        $described = $this->described($context, $category);
        $previous = (clone $described)->pluck('description', 'id')->all();
        $cleared = (clone $described)->update(['description' => null]);

        if ($cleared > 0) {
            AuditLog::record($context->tenant->id, 'category.plans_description_cleared', (int) $context->bot->userId(), $category, [
                'plans' => $cleared,
                'replaced' => $previous,
            ]);
        }

        $noun = self::noun($category);
        $context->bot->editMessageText(
            text: $cleared > 0
                ? '✅ توضیح '.Num::persian((string) $cleared)." {$noun} «{$category->name}» پاک شد."
                : "هیچ {$noun}ی در این دسته توضیح نداشت؛ چیزی تغییر نکرد.",
            reply_markup: $this->backTo("acat:{$category->id}", '🔙 بازگشت'),
        );
        $context->bot->answerCallbackQuery(text: $cleared > 0 ? 'پاک شد 🗑' : null);
    }

    // ── shared ───────────────────────────────────────────────────────────

    private function find(BotContext $context, int $categoryId): ?Category
    {
        return $context->tenant->categories()->find($categoryId);
    }

    /**
     * The plans on this shelf, of this shop — and nothing else.
     *
     * Through the tenant's own relation rather than `$category->plans()`, so the tenant column is in
     * the WHERE even where the global tenant scope is off (queue, tests). Only this category, not the
     * groups nested inside it: each of those is its own shelf with its own card and its own button.
     *
     * @return Builder<Plan>
     */
    private function plans(BotContext $context, Category $category): Builder
    {
        return $context->tenant->plans()->where('category_id', $category->id)->getQuery();
    }

    /** @return Builder<Plan> */
    private function described(BotContext $context, Category $category): Builder
    {
        return $this->plans($context, $category)->whereNotNull('description')->where('description', '!=', '');
    }

    /** «پلن» on an internet-service shelf, «محصول» on a ready-product one — the card's own word. */
    private static function noun(Category $category): string
    {
        return ProductKind::isProduct($category) ? 'محصول' : 'پلن';
    }
}
