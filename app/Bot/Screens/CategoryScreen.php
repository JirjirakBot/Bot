<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Plan;
use App\Support\AdminNav;
use App\Support\ButtonColor;
use App\Support\CategoryLabel;
use App\Support\CategoryOrder;
use App\Support\CategoryTree;
use App\Support\Num;
use App\Support\ProductKind;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Plan categories — the shelves a customer's buy screen is organised into.
 *
 * Lived in the same trait as stepped pricing, sharing nothing with it but a file. Categories decide what
 * the storefront looks like; price tiers decide what a custom build costs. Splitting them is most of the
 * value of migrating that trait: two screens each about one thing, instead of one file about two.
 *
 * Deleting a category takes its plans with it, which is why that is the only confirmed action here and
 * why the dialog states the count before asking.
 */
class CategoryScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $categories = $context->tenant->categories()->orderBy('sort_order')->orderBy('id')->get();

        // Drawn as the tree it now is: a group, then the groups inside it indented under it. A flat
        // list of twenty rows cannot say which «نت‌فلیکس» belongs to which shelf, and «جابه‌جایی» is
        // unusable without being able to see where things currently are.
        $keyboard = new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton('➕ دسته جدید', callback_data: 'catnew'));

        foreach (CategoryTree::rows($categories) as [$category, $nested]) {
            $keyboard->addRow(new InlineKeyboardButton(
                ($nested ? '↳ ' : '').($category->is_visible ? '🟢' : '🔴').' '
                    .trim(($category->icon ?? '').' '.$category->name)
                    .(ProductKind::isProduct($category)
                        ? ' · 🛍 محصول'
                        : " · {$category->default_duration_days} روز"),
                callback_data: "acat:{$category->id}",
            ));
        }
        $keyboard->addRow(AdminNav::catalogBack($context->tenant));

        $context->bot->editMessageText(
            text: "📂 دسته‌بندی‌ها\n".Ui::RULE."\nبرای مدیریت روی هر دسته بزنید:",
            reply_markup: $keyboard,
        );
        $context->bot->answerCallbackQuery();
    }

    // ── the wizard ───────────────────────────────────────────────────────

    public function create(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['cat_wizard' => []])]);

        $this->ask(
            $context,
            $admin->fresh() ?? $admin,
            'catname',
            "📂 دسته جدید\nنام دسته را بفرستید (مثال: ۱ ماهه):",
            1,
            self::STEPS,
            edit: true,
        );
        $context->bot->answerCallbackQuery();
    }

    public function saveName(BotContext $context, BotUser $admin, string $name): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        // A blank name used to be accepted here and only refused two steps later, by which point the
        // admin had answered three questions to be told «خطا در ساخت». Refuse it where it is typed.
        $name = Ui::label($name);
        if ($name === '') {
            $this->wizard->arm($admin, 'catname');
            $context->bot->sendMessage(
                text: 'نام دسته خالی است. دوباره بفرستید:',
                reply_markup: $this->stepKeyboard($admin),
            );

            return;
        }

        $wizard = array_merge($admin->meta['cat_wizard'] ?? [], ['name' => $name]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['cat_wizard' => $wizard])]);

        $this->ask(
            $context,
            $admin->fresh() ?? $admin,
            'caticon',
            "📂 دسته جدید\nیک ایموجی برای دسته بفرستید (یا - برای رد شدن):",
            2,
            self::STEPS,
        );
    }

    public function saveIcon(BotContext $context, BotUser $admin, string $icon): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $wizard = array_merge($admin->meta['cat_wizard'] ?? [], [
            // «-» skips the step. Four characters is room for one emoji plus a variation selector.
            'icon' => $icon === '-' ? null : mb_substr($icon, 0, 4),
        ]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['cat_wizard' => $wizard])]);

        $this->ask(
            $context,
            $admin->fresh() ?? $admin,
            'catdur',
            "📂 دسته جدید\nمدت پیش‌فرض (روز) را بفرستید (مثال: 30):",
            3,
            self::STEPS,
        );
    }

    /** How many questions the create wizard asks — one number, so no prompt disagrees. */
    private const STEPS = 3; // name, icon, default duration. The subtitle is optional and written from the category's card.

    /** «-» or nothing is «no subtitle»; anything else trimmed to what fits on the button. */
    private static function cleanSubtitle(string $subtitle): ?string
    {
        $subtitle = trim($subtitle);

        return ($subtitle === '' || $subtitle === '-')
            ? null
            : Ui::label($subtitle, CategoryLabel::MAX_SUBTITLE);
    }

    public function saveDuration(BotContext $context, BotUser $admin, string $duration): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $wizard = $admin->meta['cat_wizard'] ?? [];
        if (empty($wizard['name'])) {
            $context->bot->sendMessage(
                text: 'خطا در ساخت. دوباره تلاش کنید.',
                reply_markup: $this->backTo('admin:cats'),
            );

            return;
        }

        // Unlike a price, a non-number here falls back to 30 days rather than being refused — this
        // field is a convenience default that a plan can override, so guessing a common month is
        // kinder than sending the admin round the loop again. Deliberate, not an oversight.
        $days = Num::intOrNull($duration);

        $this->store($context, $admin, $wizard, $days === null ? 30 : max(1, $days));
    }

    /**
     * The one place a category is written, whichever branch of the wizard got here.
     *
     * One INSERT, so a new category is the same whichever step wrote it.
     */
    private function store(BotContext $context, BotUser $admin, array $wizard, ?int $days): void
    {
        $category = Category::create([
            'tenant_id' => $context->tenant->id,
            'name' => $wizard['name'],
            'icon' => $wizard['icon'] ?? null,
            'default_duration_days' => $days ?? 30,
            'is_visible' => true,
            // At the END of its list, not 0. Categories can be reordered now, and once a seller has
            // arranged them a newcomer at 0 would jump to the top of the list they just arranged.
            'sort_order' => CategoryOrder::nextFor($context->tenant->id, null, 'vpn'),
        ]);

        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);

        $context->bot->sendMessage(
            text: "✅ دسته «{$wizard['name']}» ساخته شد.",
            // The optional line beside the name is offered HERE, one tap away, rather than as another
            // question in the wizard — so it is found by the sellers who want it without lengthening
            // the flow for everyone who does not.
            reply_markup: new InlineKeyboardMarkup()
                ->addRow(new InlineKeyboardButton('📝 افزودن توضیح کوتاه', callback_data: "catsubask:{$category->id}"))
                ->addRow(AdminNav::catalogBack($context->tenant)),
        );
    }

    // ── one category ─────────────────────────────────────────────────────

    public function detail(BotContext $context, int $categoryId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $category = $this->find($context, $categoryId);
        if (! $category) {
            $context->bot->answerCallbackQuery(text: 'این دسته پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $keyboard = new InlineKeyboardMarkup()
            ->addRow(
                new InlineKeyboardButton(
                    $category->is_visible ? '🔴 مخفی کردن' : '🟢 نمایش',
                    callback_data: "cattoggle:{$category->id}",
                ),
                // Red like every other destructive button on a card (Ui::DESTRUCTIVE).
                new InlineKeyboardButton('🗑 حذف', callback_data: "catdelask:{$category->id}", style: Ui::DESTRUCTIVE),
            );

        // «دکمه‌ای برای ویرایش دسته‌بندی وجود نداره» — the three things the create wizard asks were
        // asked ONCE, and a typo in a category's name could only be fixed by deleting it, plans and
        // all. Each is its own one-question edit, like the subtitle below.
        $keyboard->addRow(
            new InlineKeyboardButton('✏️ ویرایش نام', callback_data: "catnameask:{$category->id}"),
            new InlineKeyboardButton('🎨 آیکون', callback_data: "caticonask:{$category->id}"),
        );
        // The customer's button colour for this category — drawn in it, as a preview.
        $keyboard->addRow(
            new InlineKeyboardButton('🖌 رنگ دکمه', callback_data: "catcolor:{$category->id}", style: ButtonColor::ofCategory($category)),
            new InlineKeyboardButton('🗂 بلوک‌های اطلاعات', callback_data: "ibc:{$category->id}"),
        );
        $keyboard->addRow(new InlineKeyboardButton('📅 مدت پیش‌فرض', callback_data: "catdurask:{$category->id}"));

        // Where it sits among the categories shown beside it, and a tap to move it — the plan card's
        // own «⬆️ بالاتر / ⬇️ پایین‌تر», offered only in the directions it can actually go.
        [$pos, $total] = CategoryOrder::position($category);
        $moves = array_values(array_filter([
            $pos > 1 ? new InlineKeyboardButton('⬆️ بالاتر', callback_data: "catord:up:{$category->id}") : null,
            $pos < $total ? new InlineKeyboardButton('⬇️ پایین‌تر', callback_data: "catord:down:{$category->id}") : null,
        ]));
        if ($moves !== []) {
            $keyboard->addRow(...$moves);
        }

        $keyboard->addRow(new InlineKeyboardButton(
            CategoryLabel::subtitle($category) === '' ? '📝 افزودن توضیح کوتاه' : '📝 ویرایش توضیح کوتاه',
            callback_data: "catsubask:{$category->id}",
        ));

        // «📄 متن بالای پلن‌ها» — read above this category's list, before anything is chosen. Not the
        // subtitle above (one line on the button) and not «توضیح همهٔ پلن‌ها» below (each plan's invoice).
        $hasIntro = CategoryLabel::intro($category) !== '';
        $listNoun = 'پلن‌ها';
        $keyboard->addRow(...array_filter([
            new InlineKeyboardButton(($hasIntro ? '📄 ویرایش متن بالای ' : '📄 افزودن متن بالای ').$listNoun, callback_data: "catintroask:{$category->id}"),
            $hasIntro ? new InlineKeyboardButton('🗑 حذف متن', callback_data: "catintrodelask:{$category->id}", style: Ui::DESTRUCTIVE) : null,
        ]));

        // One description for every plan on the shelf, instead of «📝 ویرایش توضیح» on each card in
        // turn (CategoryDescriptionScreen). Offered only where there is something to write to, and the
        // clear only where there is something to clear.
        $planCount = $category->plans()->where('tenant_id', $context->tenant->id)->count();
        if ($planCount > 0) {
            $described = $category->plans()->where('tenant_id', $context->tenant->id)
                ->whereNotNull('description')->where('description', '!=', '')->exists();
            $keyboard->addRow(...array_filter([
                new InlineKeyboardButton('📝 توضیح همهٔ پلن‌ها', callback_data: "catdescask:{$category->id}"),
                $described ? new InlineKeyboardButton('🗑 حذف توضیح همه', callback_data: "catdescclrask:{$category->id}") : null,
            ]));
        }

        $keyboard->addRow(new InlineKeyboardButton('📋 کپی این دسته', callback_data: "catclone:{$category->id}"))
            ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:cats'));

        $context->bot->editMessageText(
            text: '📂 دسته: '.trim(($category->icon ?? '').' '.$category->name)."\n".Ui::RULE."\n"
                // Exactly as the customer's button will read, so the seller is not guessing.
                .(CategoryLabel::subtitle($category) !== ''
                    ? '📝 توضیح کوتاه: '.CategoryLabel::subtitle($category)."\n👁 روی دکمه: ".CategoryLabel::button($category)."\n"
                    : '')
                .(CategoryLabel::intro($category) !== ''
                    ? '📄 متن بالای لیست: '.Ui::clip(CategoryLabel::intro($category), 80)."\n"
                    : '')
                ."📅 مدت پیش‌فرض: {$category->default_duration_days} روز\n"
                .'وضعیت: '.($category->is_visible ? '🟢 نمایش' : '🔴 مخفی')."\n"
                .'🖌 رنگ دکمه: '.ButtonColor::label(ButtonColor::ofCategory($category))."\n"
                .($total > 1 ? '↕️ جایگاه: '.Num::persian((string) $pos).' از '.Num::persian((string) $total)."\n" : '')
                .'📦 تعداد پلن: '.$planCount,
            reply_markup: $keyboard,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * «📋 کپی این دسته» — the category and every plan in it.
     *
     * Building «۳ ماهه» out of «۱ ماهه» is the commonest catalogue job there is, and it was seven
     * screens: a new category, then one «📋 کپی این پلن» per plan, then a price and a duration on
     * each copy. A plan already had a copy button; the group of them did not, which is the level a
     * seller actually thinks at.
     *
     * Hidden and with every plan inactive, like the single-plan copy: a duplicated catalogue that
     * went live on save would put «۳۰ گیگ (کپی)» at one-month prices in front of customers while the
     * seller was still editing it.
     */
    public function clone(BotContext $context, int $categoryId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $category = $this->find($context, $categoryId);
        if (! $category) {
            $context->bot->answerCallbackQuery(text: 'این دسته پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $copy = $category->replicate(['created_at', 'updated_at']);
        $copy->name = Ui::clip($category->name.' (کپی)', 60);
        $copy->is_visible = false;
        $copy->save();

        // Info blocks live in their own table, so replicate() leaves them behind — the category's
        // own here, each plan's below, as the single-plan copy (PlanScreen::clone) carries them.
        foreach ($category->infoBlocks()->get() as $block) {
            $block->replicate(['created_at', 'updated_at'])->fill(['category_id' => $copy->id])->save();
        }

        $plans = 0;
        foreach ($category->plans()->get() as $plan) {
            $planCopy = $plan->replicate(['created_at', 'updated_at']);
            $planCopy->category_id = $copy->id;
            $planCopy->is_active = false;
            $planCopy->save();

            // The per-location surcharges come along, for the same reason the single-plan copy
            // carries them: a copy on the same nodes at different prices is a pricing bug that
            // shows up as «چرا آلمان اینجا گران‌تر است؟» weeks later.
            $pivot = [];
            foreach ($plan->locations()->get() as $loc) {
                $pivot[$loc->id] = ['price_delta' => $loc->pivot->price_delta ?? 0];
            }
            if ($pivot !== []) {
                $planCopy->locations()->syncWithoutDetaching($pivot);
            }
            foreach ($plan->infoBlocks()->get() as $block) {
                $block->replicate(['created_at', 'updated_at'])->fill(['plan_id' => $planCopy->id])->save();
            }
            $plans++;
        }

        AuditLog::record($context->tenant->id, 'category.cloned', (int) $context->bot->userId(), $copy, [
            'from' => $category->id, 'plans' => $plans,
        ]);

        $context->bot->answerCallbackQuery(text: 'کپی شد ✅');
        $context->bot->editMessageText(
            text: Ui::screen('📋 کپی دسته ساخته شد',
                Ui::field('📂', 'دستهٔ تازه', trim(($copy->icon ?? '').' '.$copy->name)),
                Ui::field('📦', 'پلن کپی‌شده', Num::persian((string) $plans).' پلن'),
                '',
                '🔴 دسته مخفی است و همهٔ پلن‌هایش غیرفعال‌اند تا مدت و قیمتشان را تنظیم کنید.',
            ),
            reply_markup: new InlineKeyboardMarkup()
                ->addRow(new InlineKeyboardButton('📦 فهرست پلن‌ها', callback_data: 'admin:plans'))
                ->addRow(new InlineKeyboardButton('📂 مدیریت دستهٔ تازه', callback_data: "acat:{$copy->id}")),
        );
    }

    // ── editing what the create wizard asked ────────────────────────────

    /** «✏️ ویرایش نام» / «🎨 آیکون» / «📅 مدت پیش‌فرض» on the card — one question each. */
    public function askEdit(BotContext $context, string $field, int $categoryId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $category = $this->find($context, $categoryId);
        if (! $category) {
            $context->bot->answerCallbackQuery(text: 'این دسته پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $label = trim(($category->icon ?? '').' '.$category->name);
        [$state, $prompt] = match ($field) {
            'name' => ["catnameed:{$category->id}", "✏️ نام دستهٔ «{$label}»\n\nنام تازه را بفرستید:"],
            'icon' => ["caticoned:{$category->id}", "🎨 آیکون دستهٔ «{$label}»\n\n"
                .($category->icon ? "الان: {$category->icon}\n\n" : '')
                .'یک ایموجی بفرستید'.($category->icon ? '، یا - برای برداشتن آیکون.' : ':')],
            default => ["catdured:{$category->id}", "📅 مدت پیش‌فرض «{$label}»\n\n"
                ."الان: {$category->default_duration_days} روز\n\n"
                ."عدد تازه را به روز بفرستید (مثال: 30).\n"
                .'این عدد فقط وقتی پلن تازه در این دسته می‌سازید پیشنهاد می‌شود؛ مدت پلن‌های فعلی عوض نمی‌شود.'],
        };

        $this->ask($context, $context->user(), $state, $prompt, edit: true);
        $context->bot->answerCallbackQuery();
    }

    public function saveNameEdit(BotContext $context, BotUser $admin, int $categoryId, string $name): void
    {
        $category = $this->editable($context, $admin, $categoryId);
        if (! $category) {
            return;
        }

        $name = Ui::label($name);
        if ($name === '') {
            $this->reask($context, $admin, "catnameed:{$category->id}", 'نام دسته خالی است. دوباره بفرستید:');

            return;
        }

        $this->saveEdit($context, $admin, $category, ['name' => $name], 'category.renamed', '✅ نام دسته عوض شد.');
    }

    public function saveIconEdit(BotContext $context, BotUser $admin, int $categoryId, string $icon): void
    {
        $category = $this->editable($context, $admin, $categoryId);
        if (! $category) {
            return;
        }

        // The same rule the create wizard applies: «-» is «none», and four characters is room for one
        // emoji and its variation selector.
        $icon = trim($icon);
        $value = ($icon === '' || $icon === '-') ? null : mb_substr($icon, 0, 4);

        $this->saveEdit($context, $admin, $category, ['icon' => $value], 'category.icon_changed',
            $value === null ? '✅ آیکون برداشته شد.' : '✅ آیکون دسته عوض شد.');
    }

    public function saveDurationEdit(BotContext $context, BotUser $admin, int $categoryId, string $duration): void
    {
        $category = $this->editable($context, $admin, $categoryId);
        if (! $category) {
            return;
        }

        // Refused, not defaulted. The create wizard falls back to 30 on a non-number because it is
        // filling a blank; here the admin is REPLACING a value they can see, and quietly writing 30
        // over their 90 would be a change they did not make.
        $days = Num::intOrNull($duration);
        if ($days === null || $days < 1) {
            $this->reask($context, $admin, "catdured:{$category->id}", 'یک عدد بزرگ‌تر از صفر بفرستید (مثال: 30):');

            return;
        }

        $this->saveEdit($context, $admin, $category, ['default_duration_days' => $days], 'category.duration_changed',
            '✅ مدت پیش‌فرض شد '.Num::persian((string) $days).' روز.');
    }

    /** The category a typed edit is about, if this admin may still write it. */
    private function editable(BotContext $context, BotUser $admin, int $categoryId): ?Category
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return null;
        }

        $category = $context->tenant->categories()->find($categoryId);
        if (! $category) {
            $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
            $context->bot->sendMessage(text: 'این دسته پیدا نشد؛ ممکن است حذف شده باشد.', reply_markup: $this->backTo('admin:cats', '🔙 بازگشت'));
        }

        return $category;
    }

    /** One write, one audit row, and the way back to the card — the same for every field. */
    private function saveEdit(BotContext $context, BotUser $admin, Category $category, array $changes, string $action, string $done): void
    {
        $before = $category->only(array_keys($changes));
        $category->update($changes);
        AuditLog::record($context->tenant->id, $action, (int) $admin->telegram_id, $category, ['from' => $before, 'to' => $changes]);

        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);

        // A typed step ends in a fresh message: the only message in hand is the admin's own text.
        $context->bot->sendMessage(
            text: $done."\n👁 روی دکمه: ".CategoryLabel::button($category->fresh()),
            reply_markup: $this->backTo("acat:{$category->id}", '🔙 بازگشت'),
        );
    }

    /** «📝 توضیح کوتاه» on the card — write it, change it, or clear it with «-». */
    public function askSubtitle(BotContext $context, int $categoryId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $category = $this->find($context, $categoryId);
        if (! $category) {
            $context->bot->answerCallbackQuery(text: 'این دسته پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $current = CategoryLabel::subtitle($category);
        $this->ask(
            $context,
            $context->user(),
            "catsubed:{$category->id}",
            "📝 توضیح کوتاه «{$category->name}»\n\n"
                .($current !== '' ? "الان: {$current}\n\n" : '')
                .'یک خط بفرستید که کنار نام دسته دیده شود (مثال: حجم محدود برای کاربران عادی).'
                .($current !== '' ? "\nبرای پاک کردن، - بفرستید." : ''),
            edit: true,
        );
        $context->bot->answerCallbackQuery();
    }

    public function saveSubtitleEdit(BotContext $context, BotUser $admin, int $categoryId, string $subtitle): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $category = $context->tenant->categories()->find($categoryId);
        if (! $category) {
            $context->bot->sendMessage(text: 'این دسته پیدا نشد؛ ممکن است حذف شده باشد.', reply_markup: $this->backTo('admin:cats', '🔙 بازگشت'));

            return;
        }

        $value = self::cleanSubtitle($subtitle);
        $category->update(['subtitle' => $value]);
        AuditLog::record($context->tenant->id, 'category.subtitle_changed', (int) $admin->telegram_id, $category, ['subtitle' => $value]);

        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);

        // A typed step ends in a fresh message: the only message in hand is the admin's own text.
        $context->bot->sendMessage(
            text: $value === null
                ? '✅ توضیح کوتاه پاک شد.'
                : "✅ ذخیره شد.\n👁 روی دکمه: ".CategoryLabel::button($category->fresh()),
            reply_markup: $this->backTo("acat:{$category->id}", '🔙 بازگشت'),
        );
    }

    /** «📄 متن بالای محصولات» on the card — write it or change it; «-» clears it. */
    public function askIntro(BotContext $context, int $categoryId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $category = $this->find($context, $categoryId);
        if (! $category) {
            $context->bot->answerCallbackQuery(text: 'این دسته پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $current = CategoryLabel::intro($category);
        $noun = 'پلن‌ها';
        $this->ask(
            $context,
            $context->user(),
            "catintroed:{$category->id}",
            "📄 متن بالای {$noun} «{$category->name}»\n\n"
                .($current !== '' ? "الان:\n{$current}\n\n" : '')
                ."متنی را بفرستید که مشتری با باز کردن این دسته، بالای لیست {$noun} می‌بیند — این‌که چه می‌فروشید، چطور تحویل می‌شود، چه چیزی را باید پیش از خرید بداند.\n"
                .'می‌توانید چند خط بنویسید. حداکثر '.Num::persian((string) CategoryLabel::MAX_INTRO).' نویسه.'
                .($current !== '' ? "\nبرای پاک کردن، - بفرستید." : ''),
            edit: true,
        );
        $context->bot->answerCallbackQuery();
    }

    public function saveIntro(BotContext $context, BotUser $admin, int $categoryId, string $text): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $category = $context->tenant->categories()->find($categoryId);
        if (! $category) {
            $context->bot->sendMessage(text: 'این دسته پیدا نشد؛ ممکن است حذف شده باشد.', reply_markup: $this->backTo('admin:cats', '🔙 بازگشت'));

            return;
        }

        $value = PlanScreen::typedDescription($text);
        $cut = $value !== null && PlanScreen::descriptionOverflows($text);
        $value = $value === null ? null : mb_substr($value, 0, CategoryLabel::MAX_INTRO);
        $category->update(['intro' => $value]);
        AuditLog::record($context->tenant->id, 'category.intro_changed', (int) $admin->telegram_id, $category, ['intro' => $value]);

        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);

        $context->bot->sendMessage(
            text: $value === null
                ? '✅ متن بالای لیست پاک شد.'
                : "✅ ذخیره شد. مشتری این متن را بالای لیست می‌بیند:\n\n".$value
                    .($cut ? "\n\n✂️ متن بلندتر از ".Num::persian((string) CategoryLabel::MAX_INTRO).' نویسه بود و کوتاه شد.' : ''),
            reply_markup: $this->backTo("acat:{$category->id}", '🔙 بازگشت'),
        );
    }

    /** «🗑 حذف متن» — asks first, like every delete on a card (BotUiIntegrityTest). */
    public function confirmClearIntro(BotContext $context, int $categoryId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $category = $this->find($context, $categoryId);
        if (! $category) {
            $context->bot->answerCallbackQuery(text: 'این دسته پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $context->bot->editMessageText(
            text: "🗑 متن بالای لیست «{$category->name}» پاک شود؟\n\n".CategoryLabel::intro($category),
            reply_markup: new InlineKeyboardMarkup()
                ->addRow(
                    new InlineKeyboardButton('✅ بله، پاک شود', callback_data: "catintrodelok:{$category->id}", style: Ui::DESTRUCTIVE),
                    new InlineKeyboardButton('🔙 بازگشت', callback_data: "acat:{$category->id}"),
                ),
        );
        $context->bot->answerCallbackQuery();
    }

    public function clearIntro(BotContext $context, int $categoryId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $category = $this->find($context, $categoryId);
        if (! $category) {
            $context->bot->answerCallbackQuery(text: 'این دسته پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $category->update(['intro' => null]);
        AuditLog::record($context->tenant->id, 'category.intro_changed', (int) $context->bot->userId(), $category, ['intro' => null]);
        $context->bot->answerCallbackQuery(text: 'متن بالای لیست پاک شد.');
        $this->detail($context, (int) $category->id);
    }

    /** «⬆️ بالاتر» / «⬇️ پایین‌تر» — one place among the categories shown beside it. */
    public function reorder(BotContext $context, int $categoryId, string $direction): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $category = $this->find($context, $categoryId);
        if (! $category) {
            $context->bot->answerCallbackQuery(text: 'این دسته پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        if (! in_array($direction, ['up', 'down'], true)) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $moved = CategoryOrder::move($category, $direction);
        AuditLog::record($context->tenant->id, 'category.reordered', (int) $context->bot->userId(), $category, [
            'direction' => $direction, 'moved' => $moved,
        ]);

        // A stale keyboard can ask to move the first one up; that is a no-op, not an error.
        $context->bot->answerCallbackQuery(text: $moved ? 'جابه‌جا شد' : 'همین‌جا اول/آخر است');
        $this->detail($context, $categoryId);
    }

    public function toggle(BotContext $context, int $categoryId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $category = $this->find($context, $categoryId);
        if (! $category) {
            $context->bot->answerCallbackQuery(text: 'این دسته پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $category->update(['is_visible' => ! $category->is_visible]);
        $context->bot->answerCallbackQuery(text: $category->is_visible ? 'نمایش داده شد' : 'مخفی شد');
        $this->detail($context, $categoryId);
    }

    public function confirmDelete(BotContext $context, int $categoryId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $category = $this->find($context, $categoryId);
        if (! $category) {
            $context->bot->answerCallbackQuery(text: 'این دسته پیدا نشد؛ ممکن است حذف شده باشد.');

            return;
        }

        // The plan count is the whole reason this asks: deleting a shelf deletes the products on it.
        $plans = $context->tenant->plans()->where('category_id', $categoryId)->count();
        // …but not the shelves inside it. `parent_id` is nullOnDelete, so a group's children rise to
        // the top with their own products untouched — said here, because «{$plans} پلن حذف می‌شود»
        // over a group that visibly holds four brands reads as though the brands go too.
        $children = $category->children()->count();

        $context->bot->editMessageText(
            text: "⚠️ حذف دسته «{$category->name}»\n\n"
                ."با حذف این دسته، {$plans} پلن آن نیز حذف می‌شود. این عمل قابل بازگشت نیست."
                .($children > 0
                    ? "\n\n".Num::persian((string) $children).' دستهٔ داخلی آن حذف نمی‌شود و به سطح اول می‌آید؛ محصولاتشان دست‌نخورده می‌ماند.'
                    : '')
                ."\n\nمطمئنید؟",
            reply_markup: new InlineKeyboardMarkup()
                ->addRow(new InlineKeyboardButton('✅ بله، حذف کن', callback_data: "catdel:{$categoryId}"))
                ->addRow(new InlineKeyboardButton('❌ انصراف', callback_data: "acat:{$categoryId}")),
        );
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, int $categoryId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        if ($category = $this->find($context, $categoryId)) {
            // Its plans one by one, as MODELS, before the category goes. Left to the database's
            // cascade they vanished without Plan's `deleting` hook: their scoped discount codes stayed
            // «فعال», a product's unsold stock stayed behind with a nulled plan_id, and no audit row.
            Plan::deletingAs($context->telegramId(), function () use ($context, $category): void {
                foreach ($context->tenant->plans()->where('category_id', $category->id)->get() as $plan) {
                    $plan->delete();
                }
            });
            $category->delete();
        }
        $context->bot->answerCallbackQuery(text: 'حذف شد 🗑');
        $this->index($context);
    }

    private function find(BotContext $context, int $categoryId): ?Category
    {
        return $context->tenant->categories()->find($categoryId);
    }
}
