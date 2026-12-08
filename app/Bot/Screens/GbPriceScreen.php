<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Plan;
use App\Support\ForeignPrice;
use App\Support\GbPricing;
use App\Support\Num;
use App\Support\Ui;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «📏 بر اساس قیمت هر گیگ» — reprice a catalogue from its volumes, one rate per DURATION.
 *
 * Reached from «💱 تغییر گروهی قیمت» after its scope step (whole shop, or one category), and shares
 * that scope (BulkPriceScreen::scope). Where «+۱۰٪» moves every price by the same amount, this one
 * rewrites each plan as volume × rate — what a seller wants when the rate they buy at changed.
 *
 * ── Why a rate per duration ─────────────────────────────────────────────────────────────────
 *
 * «قیمت یک ماهه با ۲ ماهه فرق داره». The plans in scope are grouped by their length, and the seller
 * gives each group its own rate («۳۰ روز: هر گیگ ۲۵۰۰»، «۶۰ روز: هر گیگ ۲۸۰۰»). A group left without
 * one keeps its prices. Each row shows what that group charges per gigabyte today, so the new figure
 * is typed against the old one.
 *
 * Unlimited, metered, per-unit and ready-product plans have no «volume × rate» and are left alone —
 * and the screen says how many, so the seller is not surprised that they kept their price.
 *
 * The rates are held in `meta['gbprice_wizard']` while being typed; the confirm button carries a
 * token for a snapshot taken at the preview, so what is applied is exactly what was previewed, even
 * if another tab changes the rates in between.
 */
class GbPriceScreen extends BotScreen
{
    private const TITLE = '📏 قیمت‌گذاری بر اساس هر گیگ';

    private const STALE = 'این دسته پیدا نشد؛ ممکن است حذف شده باشد.';

    /** How many changed plans the preview lists one by one before it summarises. */
    private const PREVIEW_ROWS = 25;

    /** `gbp:{category}` — a fresh start for this scope. */
    public function start(BotContext $context, int $categoryId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'awaiting' => null,
            'gbprice_wizard' => ['c' => max(0, $categoryId), 'rates' => [], 'rounding' => GbPricing::ROUNDINGS[0]],
        ])]);
        $this->overview($context, $admin->fresh() ?? $admin, $categoryId, edit: true);
    }

    /** `gbpv:{category}` — back onto the overview with the rates typed so far. */
    public function show(BotContext $context, int $categoryId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        $admin = $context->user();
        if ((int) ($admin->meta['gbprice_wizard']['c'] ?? -1) !== max(0, $categoryId)) {
            $this->start($context, $categoryId);

            return;
        }
        // Left a rate prompt by its back button: the next message is not a rate.
        $this->wizard->disarm($admin);
        $this->overview($context, $admin->fresh() ?? $admin, $categoryId, edit: true);
    }

    /** The groups of this scope by duration, each with its current and its new rate. */
    public function overview(BotContext $context, BotUser $admin, int $categoryId, bool $edit): void
    {
        $bulk = app(BulkPriceScreen::class);
        $scope = $bulk->scope($context, $categoryId);
        if ($scope === false) {
            $this->say($context, $edit, self::STALE, $this->backTo('bulkprice'));

            return;
        }
        $c = max(0, $categoryId);
        [$groups, $skipped] = $this->groups($context, $scope);
        $w = $admin->meta['gbprice_wizard'] ?? [];
        $rates = array_map('intval', (array) ($w['rates'] ?? []));
        $rounding = (int) ($w['rounding'] ?? GbPricing::ROUNDINGS[0]);

        if ($groups->isEmpty()) {
            $this->say($context, $edit, Ui::screen(self::TITLE, '🎯 '.$bulk->scopeLabel($scope), '',
                'در این محدوده پلنی نیست که بشود از روی حجمش قیمت داد (پلن نامحدود، مصرفی، رایگان یا محصول آماده).'),
                $this->backTo("bpscope:{$c}"));

            return;
        }

        $lines = [
            '🎯 '.$bulk->scopeLabel($scope),
            'قیمت هر پلن = حجم × قیمت هر گیگ. برای هر مدت، قیمت هر گیگ جدا بدهید؛ مدتی که قیمت نگیرد دست نمی‌خورد.',
            '',
        ];
        $kb = InlineKeyboardMarkup::make();
        foreach ($groups as $hours => $plans) {
            $now = GbPricing::currentRate($plans);
            $new = $rates[$hours] ?? null;
            $lines[] = '⏳ '.Plan::durationPhrase((int) $hours).' — '.Num::persian((string) $plans->count()).' پلن'
                .' · الان هر گیگ '.($now !== null ? '≈ '.Ui::toman($now) : '—')
                .($new ? ' → '.Ui::toman($new) : '');
            $kb->addRow(InlineKeyboardButton::make(
                ($new ? '✅ ' : '✏️ ').Plan::durationPhrase((int) $hours).' · '.($new ? 'هر گیگ '.number_format($new) : 'قیمت هر گیگ را بدهید'),
                callback_data: "gbpr:{$c}:{$hours}",
            ));
        }
        if ($skipped > 0) {
            $lines[] = '';
            $lines[] = 'ℹ️ '.Num::persian((string) $skipped).' پلن نامحدود/مصرفی/رایگان/محصول آماده در این محدوده دست نمی‌خورد.';
        }
        $lines[] = Ui::field('🔢', 'گرد کردن', GbPricing::roundingLabel($rounding));

        $kb->addRow(InlineKeyboardButton::make('🔢 گرد کردن: '.GbPricing::roundingLabel($rounding), callback_data: "gbpround:{$c}"));
        if (array_intersect_key($rates, $groups->all()) !== []) {
            $kb->addRow(InlineKeyboardButton::make('👁 پیش‌نمایش و اعمال', callback_data: "gbpp:{$c}", style: Ui::CONFIRM));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "bpscope:{$c}"));

        $this->say($context, $edit, Ui::screen(self::TITLE, ...$lines), $kb);
    }

    /** `gbpr:{category}:{hours}` — ask one duration's rate. */
    public function askRate(BotContext $context, int $categoryId, int $hours): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        $scope = app(BulkPriceScreen::class)->scope($context, $categoryId);
        if ($scope === false) {
            $context->bot->answerCallbackQuery(text: self::STALE, show_alert: true);

            return;
        }
        [$groups] = $this->groups($context, $scope);
        $plans = $groups->get($hours);
        if (! $plans) {
            $context->bot->answerCallbackQuery(text: 'پلنی با این مدت دیگر در این محدوده نیست.', show_alert: true);

            return;
        }
        $c = max(0, $categoryId);
        $now = GbPricing::currentRate($plans);
        $this->wizard->arm($context->user(), "gbprate:{$c}:{$hours}");
        $context->bot->editMessageText(
            text: Ui::screen(self::TITLE,
                '⏳ '.Plan::durationPhrase($hours).' — '.Num::persian((string) $plans->count()).' پلن',
                $now !== null ? '💡 الان به‌طور میانگین هر گیگ '.Ui::toman($now) : '',
                '',
                'قیمت هر گیگ برای پلن‌های این مدت را به تومان بفرستید (مثلاً ۲۵۰۰).',
                '«-» بفرستید تا این مدت دست نخورد.',
            ),
            // Back to the overview rather than «❌ لغو», which would throw away the rates of the other
            // durations typed so far along with this one.
            reply_markup: $this->backTo("gbpv:{$c}"),
        );
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter `gbprate:{category}:{hours}` (KEYED). */
    public function saveRate(BotContext $context, BotUser $admin, string $step, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, 'catalog')) {
            return;
        }
        [$c, $hours] = array_map('intval', array_pad(explode(':', $step, 2), 2, '0'));
        $w = $admin->meta['gbprice_wizard'] ?? null;
        if (! is_array($w) || (int) ($w['c'] ?? -1) !== $c) {
            $w = ['c' => $c, 'rates' => [], 'rounding' => GbPricing::ROUNDINGS[0]];
        }
        if (in_array(trim($text), ['-', '–', '—'], true)) {
            unset($w['rates'][$hours]);
        } else {
            $rate = GbPricing::parseRate($text);
            if ($rate === null) {
                $this->wizard->arm($admin, "gbprate:{$c}:{$hours}");
                $context->bot->sendMessage(text: '❌ قیمت هر گیگ را فقط با رقم و به تومان بفرستید (مثلاً ۲۵۰۰)، یا «-» برای دست نزدن:', reply_markup: $this->stepKeyboard($admin));

                return;
            }
            $w['rates'][$hours] = $rate;
        }
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['gbprice_wizard' => $w])]);
        $this->overview($context, $admin->fresh() ?? $admin, $c, edit: false);
    }

    /** `gbpround:{category}` */
    public function cycleRounding(BotContext $context, int $categoryId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        $admin = $context->user();
        $w = $admin->meta['gbprice_wizard'] ?? ['c' => max(0, $categoryId), 'rates' => []];
        $w['rounding'] = GbPricing::nextRounding((int) ($w['rounding'] ?? GbPricing::ROUNDINGS[0]));
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['gbprice_wizard' => $w])]);
        $this->overview($context, $admin->fresh() ?? $admin, $categoryId, edit: true);
    }

    /** `gbpp:{category}` — every price that would move, before → after, and the confirm. */
    public function preview(BotContext $context, int $categoryId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        $bulk = app(BulkPriceScreen::class);
        $scope = $bulk->scope($context, $categoryId);
        if ($scope === false) {
            $context->bot->answerCallbackQuery(text: self::STALE, show_alert: true);

            return;
        }
        $c = max(0, $categoryId);
        $w = $context->user()->meta['gbprice_wizard'] ?? [];
        $rates = array_map('intval', (array) ($w['rates'] ?? []));
        $rounding = (int) ($w['rounding'] ?? GbPricing::ROUNDINGS[0]);
        $changes = $this->changes($context, $scope, $rates, $rounding);
        if ($changes === []) {
            $context->bot->answerCallbackQuery(text: 'با این قیمت‌ها قیمت هیچ پلنی عوض نمی‌شود.', show_alert: true);

            return;
        }

        // The snapshot the confirm applies — never the rates in meta at the moment of the tap.
        $token = Str::lower(Str::random(12));
        Cache::put($this->snapshotKey($context, $token), ['c' => $c, 'rates' => $rates, 'rounding' => $rounding], now()->addHour());

        $plans = Plan::whereIn('id', array_keys($changes))->with('category')->get()->keyBy('id');
        $lines = ['🎯 '.$bulk->scopeLabel($scope), Ui::field('🔢', 'تعداد پلن', Num::persian((string) count($changes))), ''];
        $shown = 0;
        foreach ($changes as $id => [$from, $to]) {
            if ($shown++ >= self::PREVIEW_ROWS) {
                $lines[] = '… و '.Num::persian((string) (count($changes) - self::PREVIEW_ROWS)).' پلن دیگر';
                break;
            }
            $p = $plans->get($id);
            $lines[] = ($to > $from ? '🔺 ' : '🔻 ')
                .($scope === null && $p?->category ? Ui::label((string) $p->category->name, 14).' · ' : '')
                .$p?->volumeLabel().' · '.$p?->durationLabel().': '.number_format($from).' → '.number_format($to);
        }
        $lines[] = '';
        $lines[] = '⚠️ قیمت قبلی هر پلن در «📈 تاریخچهٔ قیمت» همان پلن می‌ماند.';

        $context->bot->editMessageText(
            text: Ui::screen('👁 پیش‌نمایش — '.self::TITLE, ...$lines),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ اعمال روی '.Num::persian((string) count($changes)).' پلن', callback_data: "gbpok:{$token}", style: Ui::CONFIRM))
                ->addRow(InlineKeyboardButton::make('✏️ تغییر قیمت‌ها', callback_data: "gbpv:{$c}"))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'admin:plans')),
        );
        $context->bot->answerCallbackQuery();
    }

    /** `gbpok:{token}` — apply the previewed snapshot, all of it or none of it. */
    public function apply(BotContext $context, string $token): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        $snap = Cache::get($this->snapshotKey($context, $token));
        if (! is_array($snap)) {
            $context->bot->answerCallbackQuery(text: 'این پیش‌نمایش منقضی شده؛ دوباره پیش‌نمایش بگیرید.', show_alert: true);

            return;
        }
        $scope = app(BulkPriceScreen::class)->scope($context, (int) $snap['c']);
        if ($scope === false) {
            $context->bot->answerCallbackQuery(text: self::STALE, show_alert: true);

            return;
        }
        // One confirmation, one application — a second tap must not write a second audit row.
        $claim = $this->snapshotKey($context, $token).':done';
        if (! Cache::add($claim, true, now()->addDay())) {
            $context->bot->answerCallbackQuery(text: 'این تغییر قبلاً اعمال شده است.', show_alert: true);

            return;
        }

        $before = [];
        $after = [];
        try {
            DB::transaction(function () use ($context, $scope, $snap, &$before, &$after): void {
                $changes = $this->changes($context, $scope, array_map('intval', (array) $snap['rates']), (int) $snap['rounding']);
                foreach (Plan::whereIn('id', array_keys($changes))->where('tenant_id', $context->tenant->id)->get() as $p) {
                    [$from, $to] = $changes[$p->id];
                    // A ready config an older version priced in dollars comes off that price, as with any typed Toman figure.
                    $data = array_merge(['price_retail' => $to], ForeignPrice::detach());
                    // The reseller price keeps its distance from retail in proportion.
                    if ((int) $p->price_reseller > 0 && $from > 0) {
                        $data['price_reseller'] = (int) round((int) $p->price_reseller * $to / $from);
                    }
                    $p->update($data);
                    $before[$p->id] = $from;
                    $after[$p->id] = $to;
                }
                AuditLog::record($context->tenant->id, 'plans.gb_price', (int) $context->bot->userId(), $context->tenant, [
                    'rates' => $snap['rates'], 'rounding' => $snap['rounding'], 'plans' => count($before),
                    'before' => $before, 'after' => $after,
                ] + ($scope ? ['category_id' => $scope->id, 'category' => (string) $scope->name] : []));
            });
        } catch (Throwable $e) {
            Cache::forget($claim);
            report($e);
            $context->bot->answerCallbackQuery(text: 'اعمال قیمت‌ها ممکن نشد؛ چیزی تغییر نکرد.', show_alert: true);

            return;
        }

        Cache::forget($this->snapshotKey($context, $token));
        $admin = $context->user();
        $meta = $admin->meta ?? [];
        unset($meta['gbprice_wizard']);
        $admin->update(['meta' => $meta]);

        $context->bot->answerCallbackQuery(text: 'اعمال شد ✅');
        $context->bot->editMessageText(
            text: '✅ قیمت '.Num::persian((string) count($before)).' پلن بر اساس قیمت هر گیگ به‌روزرسانی شد.'
                .($scope ? "\n🎯 ".app(BulkPriceScreen::class)->scopeLabel($scope) : ''),
            reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:plans')),
        );
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────────────

    /**
     * The priceable plans of a scope by duration (in hours, shortest first), and how many were left out.
     *
     * @return array{0: Collection<int, Collection<int, Plan>>, 1: int}
     */
    private function groups(BotContext $context, ?Category $scope): array
    {
        $all = app(BulkPriceScreen::class)->plansIn($context, $scope)->get();
        // A plan the shop prices at zero on purpose (a free tier, a placeholder) stays free, as it does
        // under «± درصد»: a rate must not invent a price for it.
        $priceable = $all->filter(fn (Plan $p) => GbPricing::applies($p) && (int) $p->price_retail > 0);

        return [
            $priceable->groupBy(fn (Plan $p) => $p->durationHours())->sortKeys(),
            $all->count() - $priceable->count(),
        ];
    }

    /**
     * Plan id → [old price, new price] for every plan the rates actually move.
     *
     * @param  array<int,int>  $rates  duration in hours → rate
     * @return array<int, array{0:int, 1:int}>
     */
    private function changes(BotContext $context, ?Category $scope, array $rates, int $rounding): array
    {
        $out = [];
        [$groups] = $this->groups($context, $scope);
        foreach ($groups as $hours => $plans) {
            $rate = (int) ($rates[$hours] ?? 0);
            if ($rate <= 0) {
                continue;
            }
            foreach ($plans->sortBy(fn (Plan $p) => (float) $p->data_limit_gb) as $p) {
                $to = GbPricing::price((float) $p->data_limit_gb, $rate, $rounding);
                if ($to !== (int) $p->price_retail) {
                    $out[$p->id] = [(int) $p->price_retail, $to];
                }
            }
        }

        return $out;
    }

    private function snapshotKey(BotContext $context, string $token): string
    {
        return 'gbprice:'.$context->tenant->id.':'.(int) $context->bot->userId().':'.preg_replace('/[^a-z0-9]/', '', $token);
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
