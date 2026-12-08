<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Support\ForeignPrice;
use App\Support\Num;
use App\Support\Ui;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Repricing the whole catalogue at once — the one screen that edits every plan and none in particular.
 *
 * A seller whose costs moved does not want to open thirty plans; they want «+10%» applied to all of
 * them. That is a different shape from PlanScreen, where every action names an id, so it is a
 * different screen rather than four odd methods inside one.
 *
 * The operations are percentage up, percentage down, and a flat amount either way. A percentage rounds
 * to the nearest toman (not to a thousand — the price history replays old rows through adjuster(), so
 * changing the rounding would rewrite what past changes appear to have done), and no operation can
 * push a priced plan below FLOOR or move a free one off zero.
 *
 * ── Whole shop, or one category ─────────────────────────────────────────────────────────────
 *
 * It used to be the whole shop and nothing else, and «تغییر گروهی قیمت ها، قیمت دسته‌بندی های دیگه رو
 * هم تغییر میده» is what that did to a seller who meant «the six-month shelf»: the one-month plans
 * moved too. So the first question is now the SCOPE, and the category id rides on every callback
 * after it (`0` = every plan) — never in meta, where a second tab could swap it under the confirm.
 * The old two-part callbacks still mean «every plan», which is what a button left on a phone from
 * before this change said when it was drawn.
 *
 * A category means the plans filed under it — the same grouping as the «📦 پلن‌ها» list and
 * as «📝 توضیح همهٔ پلن‌ها» (CategoryDescriptionScreen).
 *
 * Owner-only, like the plan list it is reached from: a reseller's own bot has no catalogue of its own
 * to reprice (BotContext::source() is the parent's), and its menu never offers this.
 */
class BulkPriceScreen extends BotScreen
{
    /**
     * The most a single bulk operation may move the catalogue.
     *
     * 90% down rather than 100%: «۱۰۰» was accepted and `max(0, …)` turned it into a free shop —
     * every plan at zero, in one tap, with a confirmation that read «کاهش ۱۰۰٪ اعمال شود؟» and so
     * looked like exactly what the operator asked for. A typo in a percentage field should not be
     * able to give the catalogue away, and nobody discounts a whole catalogue by more than 90% on
     * purpose. The same ceiling caps an increase, where the typo («۱۰۰۰٪») is a shop nobody can buy
     * from until somebody notices.
     */
    private const MAX_PERCENT = 90;

    /**
     * What a plan may never be repriced BELOW by a bulk move.
     *
     * A fixed decrease large enough to zero a plan is the same failure with different arithmetic:
     * «-۵۰۰٬۰۰۰ تومان» across a catalogue whose cheapest plan is 80,000 sells that plan for nothing.
     * Clamped to a toman rather than to zero, because zero is a price a shop might set deliberately
     * on ONE plan and never on all of them at once.
     */
    private const FLOOR = 1000;

    /**
     * The largest flat amount one bulk move may add or take.
     *
     * A pasted wall of nines used to reach the arithmetic as PHP_INT_MAX, overflow into a float and
     * crash the preview with a TypeError — and from a forged confirm, the apply. A hundred million
     * toman is past any real repricing and still nowhere near the column's range.
     */
    private const MAX_FIXED = 100_000_000;

    /** No bulk move writes a price above this — the arithmetic stays in integer range whatever it is fed. */
    private const CEILING = 1_000_000_000_000;

    private const OPS = ['incpct', 'decpct', 'incfix', 'decfix'];

    private const STALE = 'این دسته پیدا نشد؛ ممکن است حذف شده باشد.';

    /** Step one — which plans: every plan in the shop, or one category's. */
    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('📦 همهٔ پلن‌ها ('.Num::persian((string) $context->tenant->plans()->count()).')', callback_data: 'bpscope:0'));

        // Only categories that hold a plan: a category with none would preview «۰ پلن» and change nothing.
        $counts = $context->tenant->plans()->whereNotNull('category_id')
            ->selectRaw('category_id, count(*) as n')->groupBy('category_id')->pluck('n', 'category_id');
        $categories = Category::where('tenant_id', $context->tenant->id)->whereIn('id', $counts->keys())
            ->orderBy('sort_order')->orderBy('id')->get();
        foreach ($categories as $category) {
            $kb->addRow(InlineKeyboardButton::make(
                '🗂 '.self::categoryName($category, 30).' ('.Num::persian((string) $counts[$category->id]).')',
                callback_data: "bpscope:{$category->id}",
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:plans'));

        $context->bot->editMessageText(
            text: "💱 تغییر گروهی قیمت\n━━━━━━━━━━━━━━\nقیمت کدام پلن‌ها تغییر کند؟\nهمهٔ پلن‌های فروشگاه، یا فقط پلن‌های یک دسته:",
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Step two — the kind of change, for the scope just chosen. */
    public function operations(BotContext $context, int $categoryId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        $scope = $this->scope($context, $categoryId);
        if ($scope === false) {
            $context->bot->answerCallbackQuery(text: self::STALE, show_alert: true);

            return;
        }
        $c = (int) $categoryId;
        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('➕ درصدی', callback_data: "bpopc:incpct:{$c}"),
                InlineKeyboardButton::make('➖ درصدی', callback_data: "bpopc:decpct:{$c}"),
            )
            ->addRow(
                InlineKeyboardButton::make('➕ مبلغ ثابت', callback_data: "bpopc:incfix:{$c}"),
                InlineKeyboardButton::make('➖ مبلغ ثابت', callback_data: "bpopc:decfix:{$c}"),
            )
            // A different kind of change: not «move every price by this much» but «price every plan
            // from its volume» — one rate per duration, see GbPriceScreen.
            ->addRow(InlineKeyboardButton::make('📏 بر اساس قیمت هر گیگ', callback_data: "gbp:{$c}"))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'bulkprice'));
        $context->bot->editMessageText(
            text: "💱 تغییر گروهی قیمت\n━━━━━━━━━━━━━━\n".'🎯 '.$this->scopeLabel($scope)."\n\nنوع تغییر را انتخاب کنید:\n"
                .'📏 «بر اساس قیمت هر گیگ»: قیمت هر پلن = حجم × قیمت هر گیگ، با قیمت جدا برای هر مدت (یک ماهه، دو ماهه، …).',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * The category a scope id names — null for «every plan», false for a category that is not this shop's.
     *
     * False rather than falling back to every plan: a forged or stale id must never widen a change the
     * seller meant for one shelf into the whole catalogue, which is exactly the bug this step exists for.
     */
    public function scope(BotContext $context, int $categoryId): Category|null|false
    {
        if ($categoryId <= 0) {
            return null;
        }

        return Category::where('tenant_id', $context->tenant->id)->find($categoryId) ?? false;
    }

    public function scopeLabel(?Category $category): string
    {
        return $category === null ? 'همهٔ پلن‌های فروشگاه' : 'فقط دستهٔ «'.self::categoryName($category, 40).'»';
    }

    /** A category's name, trimmed to fit a button. */
    private static function categoryName(Category $category, int $limit): string
    {
        return Ui::label((string) $category->name, $limit);
    }

    /**
     * The number typed as the amount, or null when it is not one plain whole number.
     *
     * It was «every digit in the message, glued»: «۲٫۵» became 25%, «۱۰ هزار» became ten toman, «-10»
     * on «➕ درصدی» became +10%, and a wall of nines became PHP_INT_MAX. Now the only decorations
     * read are the ones the prompt invites — a percent sign, «تومان», thousands separators, and a
     * sign that agrees with the button — and everything else is asked again.
     */
    public static function amount(string $op, string $input): ?int
    {
        $text = trim(Num::normalize($input));
        $text = trim((string) preg_replace('/\s*(٪|%|تومان|ت)$/u', '', $text));
        $sign = preg_match('/^[-−–+]/u', $text) === 1 ? mb_substr($text, 0, 1) : '';
        if ($sign !== '') {
            $down = str_starts_with($op, 'dec');
            if (($sign === '+') === $down) {
                return null;    // a sign that contradicts the button: ask, never guess which one was meant
            }
            $text = trim(mb_substr($text, 1));
        }

        return Num::whole($text);
    }

    /** The plans a scope covers. */
    public function plansIn(BotContext $context, ?Category $category): HasMany
    {
        return $context->tenant->plans()->when($category, fn ($q) => $q->where('category_id', $category->id));
    }

    public function askValue(BotContext $context, string $op, int $categoryId = 0): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        if (! in_array($op, self::OPS, true)) {
            $context->bot->answerCallbackQuery();

            return;
        }
        if ($this->scope($context, $categoryId) === false) {
            $context->bot->answerCallbackQuery(text: self::STALE, show_alert: true);

            return;
        }
        $c = max(0, $categoryId);
        $u = $context->user();
        $u->update(['meta' => array_merge($u->meta ?? [], ['awaiting' => "bulkprice:{$op}:{$c}"])]);
        $prompt = in_array($op, ['incpct', 'decpct'], true)
            ? 'درصد تغییر را بفرستید (مثلاً 10):'
            : 'مبلغ تغییر به تومان را بفرستید (مثلاً 10000):';
        $context->bot->editMessageText(text: $prompt, reply_markup: $this->cancelRow(false));
        $context->bot->answerCallbackQuery();
    }

    /**
     * After the admin sends the amount → preview the effect and offer a confirm.
     *
     * `$step` is `{op}:{category id}` — or a bare `{op}`, armed before the scope step existed.
     */
    public function save(BotContext $context, BotUser $admin, string $step, string $input): void
    {
        // The scope, not just «is an admin»: one narrowed to support after the step was armed gets no
        // preview of the catalogue's prices either.
        if (! $this->answeredByOwner($context, $admin, 'catalog')) {
            return;
        }
        [$op, $c] = array_pad(explode(':', $step, 2), 2, '0');
        if (! in_array($op, self::OPS, true)) {
            return;
        }
        $c = max(0, (int) $c);
        $scope = $this->scope($context, $c);
        if ($scope === false) {
            $context->bot->sendMessage(text: self::STALE, reply_markup: $this->backTo('bulkprice'));

            return;
        }
        $value = self::amount($op, $input);
        if ($value === null || $value <= 0) {
            $this->wizard->arm($admin, "bulkprice:{$op}:{$c}");
            $context->bot->sendMessage(
                text: in_array($op, ['incpct', 'decpct'], true)
                    ? '❌ عدد نامعتبر است. درصد را با رقم و بدون اعشار بفرستید (مثلاً ۱۰):'
                    : '❌ عدد نامعتبر است. مبلغ را فقط با رقم و به تومان بفرستید (مثلاً ۱۰۰۰۰ برای ده هزار تومان):',
                reply_markup: $this->stepKeyboard($admin),
            );

            return;
        }
        if (in_array($op, ['incfix', 'decfix'], true) && $value > self::MAX_FIXED) {
            $this->wizard->arm($admin, "bulkprice:{$op}:{$c}");
            $context->bot->sendMessage(
                text: '❌ حداکثر '.Ui::toman(self::MAX_FIXED).' در یک مرحله. مبلغ کوچک‌تری بفرستید:',
                reply_markup: $this->stepKeyboard($admin),
            );

            return;
        }
        if (in_array($op, ['incpct', 'decpct'], true) && $value > self::MAX_PERCENT) {
            $this->wizard->arm($admin, "bulkprice:{$op}:{$c}");
            $context->bot->sendMessage(
                text: '❌ حداکثر '.Num::persian((string) self::MAX_PERCENT).'٪ در یک مرحله. '
                    ."عدد کوچک‌تری بفرستید:\n"
                    .'(برای تغییر بزرگ‌تر، دو بار اعمال کنید — یک تپ نباید بتواند کل کاتالوگ را صفر کند.)',
                reply_markup: $this->stepKeyboard($admin),
            );

            return;
        }
        $plans = $this->plansIn($context, $scope)->orderBy('price_retail')->get();
        $count = $plans->count();
        // Nothing in scope — the last plan of the category moved or went while the amount was typed.
        // A confirm that would write an audit row about «۰ پلن» is not worth offering.
        if ($count === 0) {
            $context->bot->sendMessage(text: 'در این محدوده پلنی نیست؛ چیزی برای تغییر قیمت وجود ندارد.', reply_markup: $this->backTo('bulkprice'));

            return;
        }
        $desc = match ($op) {
            'incpct' => "افزایش {$value}٪",
            'decpct' => "کاهش {$value}٪",
            'incfix' => 'افزایش '.number_format($value).' تومان',
            'decfix' => 'کاهش '.number_format($value).' تومان',
        };

        // The cheapest and the dearest plan, priced both ways. «کاهش ۲۰٪ روی ۳۰ پلن اعمال شود؟» is
        // a question about arithmetic nobody does in their head; «۸۰٬۰۰۰ → ۶۴٬۰۰۰» is the same
        // question with the answer in it, and it is where a wrong operation gets caught.
        $lines = [
            Ui::field('🎯', 'پلن‌ها', $this->scopeLabel($scope)),
            Ui::field('🔢', 'تعداد پلن', Num::persian((string) $count)),
            Ui::field('📐', 'تغییر', $desc),
        ];
        $adjust = self::adjuster($op, $value);
        foreach ([['ارزان‌ترین', $plans->first()], ['گران‌ترین', $plans->last()]] as [$which, $plan]) {
            if ($plan && ($count > 1 || $which === 'ارزان‌ترین')) {
                $lines[] = Ui::field('▫️', $which, Ui::toman((int) $plan->price_retail)
                    .' → '.Ui::toman($adjust((int) $plan->price_retail)));
            }
        }
        $lines[] = '';
        $lines[] = '⚠️ این تغییر بازگشت خودکار ندارد؛ «−۱۰٪» پس از «+۱۰٪» قیمت اول را برنمی‌گرداند.';

        $kb = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make('✅ اعمال', callback_data: "bpgoc:{$op}:{$value}:{$c}", style: Ui::CONFIRM),
            InlineKeyboardButton::make('❌ انصراف', callback_data: 'admin:plans'),
        );
        $context->bot->sendMessage(text: Ui::screen('💱 تأیید تغییر گروهی قیمت', ...$lines), reply_markup: $kb);
    }

    /**
     * The arithmetic, in one place.
     *
     * Shared by the preview, the apply, and PlanScreen's price history — which replays a bulk row to
     * recover a plan's «after» from its «before». A preview or a history computed differently from
     * what was applied is worse than none, because the operator checked it.
     *
     * @return \Closure(int):int
     */
    public static function adjuster(string $op, int $value): \Closure
    {
        return function (int $base) use ($op, $value): int {
            // A plan a shop deliberately prices at zero — a free tier, a placeholder — is left where
            // it is. The floor exists to stop a bulk move from giving away plans that HAVE a price;
            // applying it to a zero would be this feature inventing one, and «+۱۰٪» silently putting
            // a price tag on the free plan is the opposite of what was asked for.
            if ($base <= 0) {
                return $base;
            }

            // In float and clamped to CEILING before it is an int again, so no input — an old audit
            // row replayed by the price history, a plan already priced absurdly — can overflow into
            // a float the int return type throws on.
            $next = match ($op) {
                'incpct' => round($base * (1 + $value / 100)),
                'decpct' => round($base * (1 - $value / 100)),
                'incfix' => (float) $base + $value,
                'decfix' => (float) $base - $value,
                default => (float) $base,
            };

            return (int) max(self::FLOOR, min(self::CEILING, $next));
        };
    }

    public function apply(BotContext $context, string $op, int $value, int $categoryId = 0): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        $scope = $this->scope($context, $categoryId);
        if ($scope === false) {
            $context->bot->answerCallbackQuery(text: self::STALE, show_alert: true);

            return;
        }
        if (! in_array($op, self::OPS, true) || $value <= 0) {
            $context->bot->answerCallbackQuery();

            return;
        }
        // Re-checked here and not only at the prompt: `bpgo:decpct:100` is a string in a message,
        // and the ceiling is worth nothing if the confirm can carry a number past it.
        if (in_array($op, ['incpct', 'decpct'], true) && $value > self::MAX_PERCENT) {
            $context->bot->answerCallbackQuery(
                text: 'حداکثر '.Num::persian((string) self::MAX_PERCENT).'٪ در یک مرحله.',
                show_alert: true,
            );

            return;
        }
        if (in_array($op, ['incfix', 'decfix'], true) && $value > self::MAX_FIXED) {
            $context->bot->answerCallbackQuery(text: 'حداکثر '.Ui::toman(self::MAX_FIXED).' در یک مرحله.', show_alert: true);

            return;
        }

        // One confirmation, one application. A double tap — or the same preview tapped again before
        // the edit below lands — compounds: «+۱۰٪» twice is +21%, and nothing on screen says it
        // happened. Claimed per preview message, the same way the mass credit claims its confirm; a
        // deliberate second round comes from a fresh preview.
        $claim = 'bulkprice:confirm:'.$context->tenant->id.':'.(int) $context->bot->chatId().':'.(int) $context->bot->messageId();
        if (! Cache::add($claim, true, now()->addDay())) {
            $context->bot->answerCallbackQuery(text: 'این تغییر قبلاً با همین تأیید اعمال شده است.', show_alert: true);

            return;
        }

        $adjust = self::adjuster($op, $value);

        $n = 0;
        // Before/after per plan, in the audit record. It was `['op', 'value', 'plans' => 3]` — enough
        // to know a bulk change happened and not enough to undo it or to answer «قیمت این پلن قبل از
        // آن چقدر بود؟», which is the first thing anybody asks after a mistaken one.
        $before = [];
        // All of it or none of it: a catalogue half repriced, with no audit row naming the half, is
        // worse than the failure that stopped it. The claim goes with a failure, so a retry can run.
        try {
            DB::transaction(function () use ($context, $scope, $adjust, $op, $value, &$n, &$before): void {
                foreach ($this->plansIn($context, $scope)->get() as $p) {
                    // A bulk move is a typed Toman figure like any other, so a ready config an older version
                    // priced in dollars is taken off that price (ForeignPrice::detach) and keeps the new
                    // Toman figure, instead of a frozen «قبلاً $…» note beside a price that just changed.
                    $data = array_merge(['price_retail' => $adjust((int) $p->price_retail)], ForeignPrice::detach());
                    if ($p->price_reseller !== null) {
                        $data['price_reseller'] = $adjust((int) $p->price_reseller);
                    }
                    $before[$p->id] = (int) $p->price_retail;
                    $p->update($data);
                    $n++;
                }
                AuditLog::record($context->tenant->id, 'plans.bulk_price', (int) $context->bot->userId(), $context->tenant, [
                    'op' => $op, 'value' => $value, 'plans' => $n, 'before' => $before,
                ] + ($scope ? ['category_id' => $scope->id, 'category' => (string) $scope->name] : []));
            });
        } catch (Throwable $e) {
            Cache::forget($claim);

            throw $e;
        }

        $context->bot->answerCallbackQuery(text: 'اعمال شد ✅');
        $context->bot->editMessageText(text: "✅ قیمت {$n} پلن به‌روزرسانی شد.".($scope ? "\n🎯 ".$this->scopeLabel($scope) : ''), reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:plans')));
    }
}
