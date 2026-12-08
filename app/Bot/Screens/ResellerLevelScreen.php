<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\ResellerLevel;
use App\Services\PricingService;
use App\Support\Num;
use App\Support\Pager;
use App\Support\ResetStrategy;
use App\Support\Ui;
use Illuminate\Support\Collection;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «💲 سطح‌های قیمت نمایندگی» — the shop's reseller price list, by level.
 *
 * A level is a name and a per-GB price. A reseller put on one (from their card, «💲 سطح قیمت») pays
 * volume × that price for every volume-priced plan, for the volume of a custom build and for extra
 * volume — so «طلایی: هر گیگ ۱٬۵۰۰» reprices every gold reseller at once, and a «🤝 فقط نماینده»
 * plan has a different price for each level without anybody typing one per plan.
 *
 * List + ➕ + card (rename, reprice, who is on it) + 🗑 with a confirmation that says who falls back
 * to their own terms. Owner-only and `catalog`-scoped, like the other price lists (PriceTierScreen).
 *
 * «📦 پلن‌های نمایندگی» lives here too: the «🤝 فقط نماینده» plans, each with what it costs on every
 * level, and a ➕ that runs the ordinary plan wizard with the plan born reseller-only.
 */
class ResellerLevelScreen extends BotScreen
{
    private const SCOPE = 'catalog';

    /** The longest level name kept — it sits on a button beside a price. */
    private const NAME_MAX = 30;

    /**
     * What a plan a level cannot price costs a reseller on one — said the same way everywhere. Their
     * own percent (or the plan's typed «🤝 قیمت نماینده», which is for resellers WITH terms); and
     * with no percent, the full price: «نماینده بدون تخفیف هم قیمت کامل بده» holds on a level too.
     */
    private const OWN_TERMS = 'پلن‌های نامحدود، ریست‌دار (حجم دوره‌ای)، مصرفی و محصولات آماده قیمت سطح ندارند: نماینده آن‌ها را با درصد تخفیف خودش (یا «🤝 قیمت نماینده»ی پلن) می‌خرد، و اگر درصد تخفیف ندارد، با قیمت کامل.';

    /** «📦 پلن‌های نمایندگی»: a level's name beside a price, and a plan's name on its own line. */
    private const LIST_LEVEL_NAME = 16;

    private const LIST_PLAN_NAME = 40;

    /**
     * Characters the plan blocks of one page may take. A message is 4096; the heading, the legend and
     * the pager take the rest. Every plan block is bounded (names are cut, prices are at most nine
     * digits), so a page is sized from the number of levels before it is drawn — see plansPerPage().
     */
    private const LIST_BUDGET = 3000;

    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        $levels = $this->levels($context);
        $counts = Reseller::where('parent_tenant_id', $context->tenant->id)
            ->whereIn('price_level_id', $levels->pluck('id')->all() ?: [0])
            ->selectRaw('price_level_id, count(*) as n')->groupBy('price_level_id')->pluck('n', 'price_level_id');

        $kb = InlineKeyboardMarkup::make();
        foreach ($levels as $level) {
            $kb->addRow(
                InlineKeyboardButton::make(
                    '💲 '.Ui::label((string) $level->name, self::NAME_MAX).' · هر گیگ '.number_format($level->price_per_gb)
                        .' · '.Num::persian((string) (int) ($counts[$level->id] ?? 0)).' نماینده',
                    callback_data: "rlvl:{$level->id}",
                ),
                InlineKeyboardButton::make('🗑', callback_data: "rlvldelask:{$level->id}"),
            );
        }
        if ($levels->count() < ResellerLevel::MAX) {
            $kb->addRow(InlineKeyboardButton::make('➕ افزودن سطح', callback_data: 'rlvlnew', style: Ui::PRIMARY));
        }
        $kb->addRow(InlineKeyboardButton::make('📦 پلن‌های نمایندگی', callback_data: 'rlvlplans'));
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rshub'));

        $lines = [
            'هر سطح یک قیمت برای هر گیگ دارد. نماینده‌ای که روی یک سطح است:',
            '• پلن‌های حجمی را به قیمت «حجم × قیمت هر گیگ سطح» می‌خرد؛',
            '• حجمِ سرویس دلخواه و حجم اضافه را هم به همین قیمت می‌خرد؛',
            '• درصد تخفیف خودش و «🤝 قیمت نماینده»ی پلن روی این‌ها اعمال نمی‌شود؛',
            '• هیچ‌وقت بیشتر از قیمت خرده‌فروشی همان پلن یا همان حجم نمی‌پردازد.',
            '',
            self::OWN_TERMS,
            'وقتی «سرویس دلخواه» برای مشتری‌ها خاموش است، نماینده فقط سرویس حجم‌دار می‌سازد، نه نامحدود.',
            'سطح هر نماینده از کارت خودش («💲 سطح قیمت») تعیین می‌شود.',
        ];
        if ($levels->isEmpty()) {
            $lines[] = '';
            $lines[] = 'هنوز سطحی نساخته‌اید.';
        }

        $context->bot->editMessageText(
            text: Ui::screen('💲 سطح‌های قیمت نمایندگی', ...$lines),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function detail(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $level = $this->find($context, $id);
        if (! $level) {
            return;
        }

        $resellers = Reseller::where('parent_tenant_id', $context->tenant->id)->where('price_level_id', $level->id)
            ->with('botUser')->orderBy('id')->take(15)->get();
        $total = Reseller::where('parent_tenant_id', $context->tenant->id)->where('price_level_id', $level->id)->count();

        $lines = [
            Ui::field('🏷', 'نام', e((string) $level->name)),
            Ui::field('💵', 'قیمت هر گیگ', Ui::toman($level->price_per_gb)),
            Ui::field('🤝', 'نمایندگان این سطح', Num::persian((string) $total)),
            Ui::field('🎖', 'حداقل امتیاز خودکار', $level->min_score !== null ? Num::persian((string) $level->min_score) : 'بدون حداقل (فقط دستی)'),
        ];
        foreach ($resellers as $r) {
            $lines[] = '• '.e((string) ($r->botUser?->first_name ?: 'نماینده #'.$r->id));
        }
        if ($total > $resellers->count()) {
            $lines[] = '• و '.Num::persian((string) ($total - $resellers->count())).' نمایندهٔ دیگر';
        }
        $lines[] = '';
        $lines[] = 'مثال: پلن ۵۰ گیگ برای این سطح '.Ui::toman(50 * $level->price_per_gb).' است.';

        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('✏️ نام', callback_data: "rlvlname:{$level->id}"),
                InlineKeyboardButton::make('💵 قیمت هر گیگ', callback_data: "rlvlprice:{$level->id}"),
            )
            ->addRow(InlineKeyboardButton::make('🎖 حداقل امتیاز', callback_data: "rtrustmin:{$level->id}"))
            ->addRow(InlineKeyboardButton::make('🗑 حذف سطح', callback_data: "rlvldelask:{$level->id}", style: Ui::DESTRUCTIVE))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rlvls'));

        $context->bot->editMessageText(
            text: Ui::screen('💲 سطح قیمت', ...$lines),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    // ── ➕ a new level: name, then price ────────────────────────────────

    public function addStart(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if ($this->levels($context)->count() >= ResellerLevel::MAX) {
            $context->bot->answerCallbackQuery(text: 'حداکثر '.Num::persian((string) ResellerLevel::MAX).' سطح می‌توانید داشته باشید.', show_alert: true);

            return;
        }

        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['rlevel_wizard' => []])]);
        $this->ask($context, $admin->fresh() ?? $admin, 'rlvladdname', '💲 سطح تازه — نام سطح را بفرستید (مثلاً «طلایی»):', 1, 2, edit: true);
    }

    public function saveNewName(BotContext $context, BotUser $admin, string $name): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        $name = $this->cleanName($name);
        if ($name === '') {
            $this->reask($context, $admin, 'rlvladdname', 'نام خالی است. نام سطح را بفرستید:');

            return;
        }

        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'rlevel_wizard' => array_merge($admin->meta['rlevel_wizard'] ?? [], ['name' => $name]),
        ])]);
        $this->ask($context, $admin->fresh() ?? $admin, 'rlvladdprice', '💲 سطح «'.$name.'» — قیمت هر گیگ (تومان) را بفرستید:', 2, 2);
    }

    public function saveNewPrice(BotContext $context, BotUser $admin, string $input): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        $name = (string) ($admin->meta['rlevel_wizard']['name'] ?? '');
        if ($name === '') {
            $context->bot->sendMessage(text: 'نشست منقضی شد. دوباره از «💲 سطح‌های قیمت» شروع کنید.', reply_markup: $this->backTo('rlvls'));

            return;
        }
        $price = $this->price($input);
        if ($price === null) {
            $this->reask($context, $admin, 'rlvladdprice', 'قیمت هر گیگ را به تومان، عدد صحیح و بیشتر از صفر بفرستید (مثلاً 1500 — بدون اعشار):');

            return;
        }
        if ($this->levels($context)->count() >= ResellerLevel::MAX) {
            $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
            $context->bot->sendMessage(text: 'حداکثر '.Num::persian((string) ResellerLevel::MAX).' سطح می‌توانید داشته باشید.', reply_markup: $this->backTo('rlvls'));

            return;
        }

        $level = ResellerLevel::create(['tenant_id' => $context->tenant->id, 'name' => $name, 'price_per_gb' => $price]);
        AuditLog::record($context->tenant->id, 'reseller_level.created', (int) $admin->telegram_id, $level, ['name' => $name, 'price_per_gb' => $price]);
        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);

        $context->bot->sendMessage(
            text: "✅ سطح «{$name}» ساخته شد: هر گیگ ".number_format($price)." تومان.\nاز کارت هر نماینده («💲 سطح قیمت») او را روی این سطح بگذارید.",
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('💲 سطح‌ها', callback_data: 'rlvls'))
                ->addRow(InlineKeyboardButton::make('📋 فهرست نمایندگان', callback_data: 'admin:resellers')),
        );
    }

    // ── edit one field ───────────────────────────────────────────────────

    public function askName(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, self::SCOPE) || ! ($level = $this->find($context, $id))) {
            return;
        }
        $this->ask($context, $context->user(), "rlvlsetname:{$level->id}", '✏️ نام تازهٔ سطح «'.$level->name.'» را بفرستید:', edit: true);
    }

    public function askPrice(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, self::SCOPE) || ! ($level = $this->find($context, $id))) {
            return;
        }
        $this->ask(
            $context,
            $context->user(),
            "rlvlsetprice:{$level->id}",
            '💵 قیمت تازهٔ هر گیگ برای سطح «'.$level->name.'» (الان '.number_format($level->price_per_gb)." تومان):\n"
                .'روی خریدهای بعدی همهٔ نمایندگان این سطح اثر می‌کند؛ فاکتورهای صادرشده عوض نمی‌شوند.',
            edit: true,
        );
    }

    public function saveName(BotContext $context, BotUser $admin, int $id, string $name): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        $level = ResellerLevel::where('tenant_id', $context->tenant->id)->find($id);
        if (! $level) {
            $this->wizard->clear($admin);
            $context->bot->sendMessage(text: 'این سطح پیدا نشد؛ ممکن است حذف شده باشد.', reply_markup: $this->backTo('rlvls'));

            return;
        }
        $name = $this->cleanName($name);
        if ($name === '') {
            $this->reask($context, $admin, "rlvlsetname:{$id}", 'نام خالی است. نام سطح را بفرستید:');

            return;
        }

        $was = (string) $level->name;
        $level->update(['name' => $name]);
        AuditLog::record($context->tenant->id, 'reseller_level.renamed', (int) $admin->telegram_id, $level, ['from' => $was, 'to' => $name]);
        $this->wizard->clear($admin);
        $context->bot->sendMessage(text: "✅ نام سطح «{$name}» شد.", reply_markup: $this->backTo("rlvl:{$id}", '🔙 بازگشت'));
    }

    public function savePrice(BotContext $context, BotUser $admin, int $id, string $input): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        $level = ResellerLevel::where('tenant_id', $context->tenant->id)->find($id);
        if (! $level) {
            $this->wizard->clear($admin);
            $context->bot->sendMessage(text: 'این سطح پیدا نشد؛ ممکن است حذف شده باشد.', reply_markup: $this->backTo('rlvls'));

            return;
        }
        $price = $this->price($input);
        if ($price === null) {
            $this->reask($context, $admin, "rlvlsetprice:{$id}", 'قیمت هر گیگ را به تومان، عدد صحیح و بیشتر از صفر بفرستید (مثلاً 1500 — بدون اعشار):');

            return;
        }

        $was = (int) $level->price_per_gb;
        $level->update(['price_per_gb' => $price]);
        // A price change on a price list is the one edit here worth a line: «why did my plans get
        // dearer on Tuesday» has an answer.
        AuditLog::record($context->tenant->id, 'reseller_level.repriced', (int) $admin->telegram_id, $level, ['from' => $was, 'to' => $price]);
        $this->wizard->clear($admin);
        $context->bot->sendMessage(
            text: '✅ قیمت هر گیگ سطح «'.$level->name.'» از '.number_format($was).' به '.number_format($price).' تومان تغییر کرد.',
            reply_markup: $this->backTo("rlvl:{$id}", '🔙 بازگشت'),
        );
    }

    // ── 🗑 delete, with who falls back to what ───────────────────────────

    public function confirmDelete(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, self::SCOPE) || ! ($level = $this->find($context, $id))) {
            return;
        }
        $count = Reseller::where('parent_tenant_id', $context->tenant->id)->where('price_level_id', $level->id)->count();

        $context->bot->editMessageText(
            text: Ui::screen('🗑 حذف سطح «'.e((string) $level->name).'»', ...[
                Ui::field('🤝', 'نمایندگان این سطح', Num::persian((string) $count)),
                '',
                $count > 0
                    ? 'این نماینده‌ها بی‌سطح می‌شوند و از خرید بعدی با شرایط خودشان خرید می‌کنند: درصد تخفیف خودشان (یا «🤝 قیمت نماینده»ی پلن)؛ نماینده‌ای که درصد تخفیف ندارد، قیمت کامل می‌پردازد.'
                    : 'هیچ نماینده‌ای روی این سطح نیست.',
            ]),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "rlvldel:{$level->id}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "rlvl:{$level->id}")),
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $level = ResellerLevel::where('tenant_id', $context->tenant->id)->find($id);
        if (! $level) {
            $context->bot->answerCallbackQuery(text: 'این سطح پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
            $this->index($context);

            return;
        }

        // `resellers.price_level_id` nulls on delete; counted first, for the audit line.
        $count = Reseller::where('parent_tenant_id', $context->tenant->id)->where('price_level_id', $level->id)->count();
        AuditLog::record($context->tenant->id, 'reseller_level.deleted', $context->telegramId(), $level, [
            'name' => (string) $level->name,
            'price_per_gb' => (int) $level->price_per_gb,
            'resellers' => $count,
        ]);
        $level->delete();

        $context->bot->answerCallbackQuery(text: 'سطح حذف شد 🗑');
        $this->index($context);
    }

    // ── 📦 the reseller-only plans ───────────────────────────────────────

    /**
     * Every «🤝 فقط نماینده» plan, with what it costs on each level — the price list as a reseller
     * meets it, the retail cap applied (PricingService::levelPriceAt) — and a ➕ that starts the
     * ordinary plan wizard with the plan born reseller-only.
     *
     * Paged, and each page sized so its text fits one message: with twenty levels a single plan's
     * line of prices is several hundred characters, and a `take(30)` of those was a message Telegram
     * refused to draw at all.
     */
    public function plans(BotContext $context, int $page = 0): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        $levels = $this->levels($context);
        $query = Plan::where('tenant_id', $context->tenant->id)->where('visibility', 'reseller_only');
        $total = (clone $query)->count();
        $perPage = self::plansPerPage($levels->count());
        $page = Pager::clamp($page, $total, $perPage);
        $plans = $query->orderBy('sort_order')->orderBy('id')
            ->offset(Pager::offset($page, $perPage))->limit($perPage)->get();

        $kb = InlineKeyboardMarkup::make();
        $lines = [];
        $capped = false;
        foreach ($plans as $plan) {
            $kb->addRow(InlineKeyboardButton::make(
                ($plan->is_active ? '' : '⏸ ').Ui::label((string) $plan->name, self::LIST_PLAN_NAME),
                callback_data: "aplan:{$plan->id}",
            ));
            $lines[] = '📦 '.e(Ui::label((string) $plan->name, self::LIST_PLAN_NAME)).' — خرده‌فروشی '.number_format((int) $plan->price_retail);
            if (! PricingService::pricedByVolume($plan)) {
                $lines[] = ResetStrategy::of($plan) !== null
                    ? '   ریست دوره‌ای حجم ('.ResetStrategy::label($plan->data_reset).') — قیمت سطح ندارد؛ با شرایط خود نماینده'
                    : '   بدون قیمت سطح (نامحدود/مصرفی/آماده) — با شرایط خود نماینده';
            } elseif ($levels->isNotEmpty()) {
                $lines[] = '   '.$levels->map(function (ResellerLevel $l) use ($plan, &$capped): string {
                    $price = PricingService::levelPriceAt($plan, (int) $l->price_per_gb);
                    $cap = $price !== null && PricingService::levelCapped($plan, (int) $l->price_per_gb);
                    $capped = $capped || $cap;

                    return e(Ui::label((string) $l->name, self::LIST_LEVEL_NAME)).' '
                        .($price === null ? '—' : number_format($price))
                        .($cap ? ' (سقف)' : '');
                })->implode(' · ');
            }
        }
        Pager::addNav($kb, $total, $page, fn (int $pg) => "rlvlplanpg:{$pg}", $perPage);
        $kb->addRow(InlineKeyboardButton::make('➕ پلن نمایندگی تازه', callback_data: 'rlvlplannew', style: Ui::PRIMARY));
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rlvls'));

        $head = [
            'پلن‌هایی که فقط نماینده‌ها می‌بینند («🤝 فقط نماینده»). مشتری عادی نه این پلن‌ها را می‌بیند، نه دسته‌ای که فقط از این پلن‌ها پر شده.',
        ];
        if (($label = Pager::label($total, $page, $perPage)) !== '') {
            $head[] = '📄 '.$label;
        }
        $head[] = '';
        if ($plans->isEmpty()) {
            $head[] = 'هنوز پلن نمایندگی ندارید. با «➕ پلن نمایندگی تازه» بسازید، یا روی کارت هر پلن «👁 نمایش» را روی «فقط نماینده» بگذارید.';
        }
        if ($levels->isEmpty() && $plans->isNotEmpty()) {
            $head[] = 'سطحی نساخته‌اید؛ تا وقتی نماینده روی سطحی نیست، با درصد تخفیف خودش خرید می‌کند (بدون تخفیف: قیمت کامل).';
            $head[] = '';
        }
        if ($plans->isNotEmpty()) {
            // «شرایط خود نماینده» spelled out once, rather than on every line it applies to.
            $lines[] = '';
            $lines[] = 'ℹ️ شرایط خود نماینده: درصد تخفیف خودش (یا «🤝 قیمت نماینده»ی پلن)؛ بدون تخفیف، قیمت کامل.';
            if ($capped) {
                $lines[] = 'ℹ️ (سقف): قیمت سطح از قیمت خرده‌فروشی پلن بیشتر می‌شد؛ نماینده همان قیمت خرده‌فروشی را می‌پردازد.';
            }
        }

        $context->bot->editMessageText(
            text: Ui::screen('📦 پلن‌های نمایندگی', ...[...$head, ...$lines]),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /** «➕ پلن نمایندگی تازه» — the ordinary plan wizard, told to make the plan reseller-only. */
    public function newPlan(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        app(PlanScreen::class)->create($context, visibility: 'reseller_only');
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** @return Collection<int, ResellerLevel> */
    private function levels(BotContext $context)
    {
        return ResellerLevel::where('tenant_id', $context->tenant->id)->orderBy('price_per_gb')->orderBy('id')->get();
    }

    private function find(BotContext $context, int $id): ?ResellerLevel
    {
        $level = ResellerLevel::where('tenant_id', $context->tenant->id)->find($id);
        if (! $level) {
            $context->bot->answerCallbackQuery(text: 'این سطح پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }

        return $level;
    }

    private function cleanName(string $name): string
    {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags($name)) ?? ''), 0, self::NAME_MAX);
    }

    /**
     * How many plans one page of «📦 پلن‌های نمایندگی» holds with `$levels` levels: as many bounded
     * plan blocks as fit LIST_BUDGET, between one and a normal page.
     *
     * A block is the plan's line (an icon, a cut name, «خرده‌فروشی» and a nine-digit price) and either
     * its line of level prices — per level a cut name, a price and « (سقف)», joined by « · » — or the
     * one-line reason it has none.
     */
    private static function plansPerPage(int $levels): int
    {
        $planLine = 4 + self::LIST_PLAN_NAME + 30;
        $priceLine = 3 + $levels * (self::LIST_LEVEL_NAME + 1 + 11 + 6 + 3);
        $block = $planLine + max(110, $priceLine);

        return max(1, min(Pager::PER_PAGE, intdiv(self::LIST_BUDGET, $block)));
    }

    /**
     * A per-GB price: a whole number of toman — Persian or Latin digits, thousands separators and a
     * trailing «تومان» allowed — above zero, below an amount nobody means.
     *
     * Not «every digit in the text»: that read «1500.5» as 15005 and «1.5» as 15, and saved a price
     * ten or a thousand times off with a ✅.
     */
    private function price(string $input): ?int
    {
        $price = Num::whole((string) preg_replace('/\s*(تومان|ت)$/u', '', trim($input)));
        if ($price === null || $price <= 0 || $price > 999_999_999) {
            return null;
        }

        return $price;
    }
}
