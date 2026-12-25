<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Plan;
use App\Support\GbPricing;
use App\Support\Num;
use App\Support\PlanLabel;
use App\Support\PlanOrder;
use App\Support\Ui;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «🪄 چند پلن با قیمت هر گیگ» — a whole shelf of one duration in one pass.
 *
 * A seller opening a server adds the same plan five times: «۱۰ گیگ یک ماهه», «۲۰ گیگ یک ماهه», … each
 * through the full eight-step wizard, each priced by multiplying in their head. This is the same
 * wizard (PlanScreen, with `batch` in the bag) with three steps swapped out:
 *
 *   name   → none: each plan is named after its own volume («۲۵ گیگ»)
 *   volume → a keyboard of suggested volumes to tick, plus any typed one
 *   price  → ONE per-gigabyte rate; every plan's price is volume × rate, rounded (GbPricing)
 *
 * Panel, locations, category, duration, device limit and reset are asked exactly as for one plan,
 * and every plan is written by PlanScreen::createFromWizard — so a batch plan is indistinguishable
 * from one made by hand.
 *
 * ── Never a second «۳۰ گیگ» on the shelf ────────────────────────────────────────────────────
 *
 * A volume the category already sells at this duration is neither suggested nor accepted: two «۳۰
 * گیگ یک ماهه» side by side at two prices is a shelf the customer cannot read. They are listed on the
 * picker instead, so the seller sees why a number is missing.
 *
 * ── Sorted by volume afterwards ─────────────────────────────────────────────────────────────
 *
 * New plans would otherwise land after everything already there, so a batch of «۲۵، ۴۰» added to a
 * shelf of «۱۰، ۳۰، ۵۰» read «۱۰، ۳۰، ۵۰، ۲۵، ۴۰». PlanOrder::sortByVolume puts that duration's plans
 * back in volume order, smallest first.
 */
class PlanBatchScreen extends BotScreen
{
    private const TITLE = '🪄 چند پلن با قیمت هر گیگ';

    private const STALE = 'این ساخت پلن منقضی شده؛ لطفاً از ابتدا شروع کنید.';

    /** Step 6 — tick the volumes. Drawn after the duration (a new message) or redrawn in place. */
    public function volumes(BotContext $context, BotUser $admin, bool $edit = false): void
    {
        $w = $admin->meta['plan_wizard'] ?? [];
        if (! $this->usable($w, needsDuration: true)) {
            $this->stale($context, $edit);

            return;
        }
        $taken = $this->takenVolumes($context, $w);
        if (! array_key_exists('vols', $w)) {
            $w['vols'] = array_values(array_filter(GbPricing::PRESELECTED, fn ($gb) => ! isset($taken[self::key($gb)])));
            $w['extra_vols'] = [];
        }
        // A volume another admin added to the shelf while this one was ticking drops out here.
        $w['vols'] = array_values(array_filter(array_map('floatval', (array) $w['vols']), fn ($gb) => ! isset($taken[self::key($gb)])));
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['plan_wizard' => $w])]);

        // A button step, replayable by «◀️ مرحله قبل» from the device-limit step (`pbvols`), and armed
        // so a typed number adds a volume of the seller's own.
        $this->wizard->pushNav($admin, 'pbvols', ...PlanScreen::at($w, 'gb'));
        $this->wizard->arm($admin->fresh() ?? $admin, 'pbvol');

        $selected = array_flip(array_map(fn ($gb) => self::key($gb), $w['vols']));
        $offer = array_unique(array_merge(GbPricing::SUGGESTED, array_map('floatval', (array) ($w['extra_vols'] ?? []))), SORT_REGULAR);
        sort($offer);

        // Every suggestion stays on the grid — a volume already on the shelf is marked «📌», not
        // removed, so the grid is the same for every duration and a missing number never looks like
        // a bug. Tapping one says why it cannot be ticked.
        $kb = new InlineKeyboardMarkup;
        foreach (array_chunk($offer, 4) as $row) {
            $kb->addRow(...array_map(fn ($gb) => new InlineKeyboardButton(
                match (true) {
                    isset($taken[self::key($gb)]) => '📌 ',
                    isset($selected[self::key($gb)]) => '✅ ',
                    default => '',
                }.Num::persian(Ui::gb((float) $gb)),
                callback_data: 'pbv:'.Ui::gb((float) $gb),
            ), $row));
        }
        $n = count($w['vols']);
        if ($n > 0) {
            $kb->addRow(new InlineKeyboardButton('▶️ ادامه — '.Num::persian((string) $n).' پلن', callback_data: 'pbvok', style: Ui::CONFIRM));
        }
        $kb->addRow(
            new InlineKeyboardButton('◀️ مرحله قبل', callback_data: 'wizback'),
            new InlineKeyboardButton('❌ لغو', callback_data: 'cancel'),
        );

        $lines = [
            '📦 حجم پلن‌ها را انتخاب کنید؛ برای هر حجمِ تیک‌خورده یک پلن ساخته می‌شود.',
            '✍️ حجم دیگری می‌خواهید؟ عددش را بفرستید (هر پیام یک حجم، مثلاً ۳۵).',
            '',
            Ui::field('⏳', 'مدت همهٔ پلن‌ها', Plan::durationPhrase(self::hours($w))),
            Ui::field('✅', 'انتخاب‌شده', $n > 0 ? self::volumeList($w['vols']).' ('.Num::persian((string) $n).' پلن)' : 'هیچ‌کدام'),
        ];
        if ($taken !== []) {
            $lines[] = Ui::field('📌', 'در این دسته با همین مدت هست', self::volumeList(array_values($taken)));
            $lines[] = 'حجم‌های 📌 دوباره ساخته نمی‌شوند.';
        }
        $text = $this->steps->prompt(Ui::screen(self::TITLE, ...$lines), ...PlanScreen::at($w, 'gb'));

        if ($edit) {
            $context->bot->editMessageText(text: $text, reply_markup: $kb);
            $context->bot->answerCallbackQuery();

            return;
        }
        $context->bot->sendMessage(text: $text, reply_markup: $kb);
    }

    /** `pbvols` — «◀️ مرحله قبل» back onto the picker. */
    public function redraw(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $this->volumes($context, $context->user(), edit: true);
    }

    /** `pbv:{gb}` — tick or untick one volume. */
    public function toggle(BotContext $context, string $gb): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $admin = $context->user();
        $w = $admin->meta['plan_wizard'] ?? [];
        $value = Plan::parseVolume($gb);
        if (! $this->usable($w, needsDuration: true) || $value === null || $value <= 0) {
            $this->stale($context, true);

            return;
        }
        if (isset($this->takenVolumes($context, $w)[self::key($value)])) {
            $context->bot->answerCallbackQuery(text: '📌 پلن '.Num::persian(Ui::gb($value)).' گیگ با همین مدت در این دسته هست؛ دوباره ساخته نمی‌شود.', show_alert: true);

            return;
        }
        $vols = array_map('floatval', (array) ($w['vols'] ?? []));
        $at = array_search(self::key($value), array_map(fn ($v) => self::key($v), $vols), true);
        if ($at !== false) {
            array_splice($vols, $at, 1);
        } else {
            if (count($vols) >= GbPricing::MAX_BATCH) {
                $context->bot->answerCallbackQuery(text: 'حداکثر '.Num::persian((string) GbPricing::MAX_BATCH).' پلن در یک مرحله.', show_alert: true);

                return;
            }
            $vols[] = $value;
        }
        sort($vols);
        $w['vols'] = $vols;
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['plan_wizard' => $w])]);
        $this->volumes($context, $admin->fresh() ?? $admin, edit: true);
    }

    /** TextRouter `pbvol` — a volume the suggestions do not have, typed one per message. */
    public function typedVolume(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'catalog')) {
            return;
        }
        $w = $admin->meta['plan_wizard'] ?? [];
        if (! $this->usable($w, needsDuration: true)) {
            $this->stale($context, false);

            return;
        }
        $gb = Plan::parseVolume($text);
        if ($gb === null || $gb <= 0) {
            $this->reask($context, $admin, 'pbvol', '❌ یک حجم بفرستید، با رقم و بزرگ‌تر از صفر (مثلاً ۳۵ یا ۰.۵). نامحدود را نمی‌شود بر اساس هر گیگ قیمت داد:');

            return;
        }
        if (isset($this->takenVolumes($context, $w)[self::key($gb)])) {
            $this->reask($context, $admin, 'pbvol', '❌ پلن '.Num::persian(Ui::gb($gb)).' گیگ با همین مدت در این دسته هست. حجم دیگری بفرستید:');

            return;
        }
        $vols = array_map('floatval', (array) ($w['vols'] ?? []));
        $keys = array_map(fn ($v) => self::key($v), $vols);
        if (! in_array(self::key($gb), $keys, true)) {
            if (count($vols) >= GbPricing::MAX_BATCH) {
                $this->reask($context, $admin, 'pbvol', '❌ حداکثر '.Num::persian((string) GbPricing::MAX_BATCH).' پلن در یک مرحله. اول چند حجم را از تیک دربیاورید.');

                return;
            }
            $vols[] = $gb;
        }
        sort($vols);
        $w['vols'] = $vols;
        $w['extra_vols'] = array_values(array_unique(array_merge(array_map('floatval', (array) ($w['extra_vols'] ?? [])), [$gb]), SORT_REGULAR));
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['plan_wizard' => $w])]);
        $this->volumes($context, $admin->fresh() ?? $admin);
    }

    /** `pbvok` — the volumes are chosen; on to the device limit, as for a single plan. */
    public function volumesDone(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $admin = $context->user();
        $w = $admin->meta['plan_wizard'] ?? [];
        if (! $this->usable($w, needsDuration: true)) {
            $this->stale($context, true);

            return;
        }
        $vols = array_map('floatval', (array) ($w['vols'] ?? []));
        if ($vols === []) {
            $context->bot->answerCallbackQuery(text: 'حداقل یک حجم را انتخاب کنید.', show_alert: true);

            return;
        }
        // The largest volume stands in for «the» volume, so the reset step (offered only to a capped
        // plan) is asked exactly as for one plan.
        $w['gb'] = max($vols);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['plan_wizard' => $w])]);
        app(PlanScreen::class)->askIpLimit($context, $admin->fresh() ?? $admin, $w, edit: true);
    }

    /** Step 8 — the per-gigabyte rate, in place of PlanScreen's price. */
    public function askRate(BotContext $context, BotUser $admin, array $w, bool $edit = false): void
    {
        $hint = '';
        $current = GbPricing::currentRate($context->tenant->plans()->where('category_id', (int) ($w['category_id'] ?? 0))->get()
            ->filter(fn (Plan $p) => GbPricing::applies($p) && $p->durationHours() === self::hours($w)));
        if ($current !== null) {
            $hint = "\n💡 پلن‌های فعلی همین دسته با همین مدت: میانگین هر گیگ ".Ui::toman($current);
        }
        $this->ask(
            $context,
            $admin,
            'pbrate',
            self::TITLE."\n💵 قیمت هر گیگ (تومان) را بفرستید.\nقیمت هر پلن = حجم × همین عدد؛ قبل از ساخت پیش‌نمایش را می‌بینید.".$hint,
            PlanScreen::at($w, 'price')[0],
            PlanScreen::at($w, 'price')[1],
            edit: $edit,
        );
    }

    /** TextRouter `pbrate`. */
    public function saveRate(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'catalog')) {
            return;
        }
        $w = $admin->meta['plan_wizard'] ?? [];
        if (! $this->usable($w, needsDuration: true) || ((array) ($w['vols'] ?? [])) === []) {
            $this->stale($context, false);

            return;
        }
        $rate = GbPricing::parseRate($text);
        if ($rate === null) {
            $this->reask($context, $admin, 'pbrate', '❌ قیمت هر گیگ را فقط با رقم و به تومان بفرستید (مثلاً ۲۵۰۰):');

            return;
        }
        $w['rate'] = $rate;
        $w['rounding'] = (int) ($w['rounding'] ?? GbPricing::ROUNDINGS[0]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['plan_wizard' => $w])]);
        // Still armed: another number typed on the preview simply re-prices it.
        $this->wizard->arm($admin->fresh() ?? $admin, 'pbrate');
        $this->preview($context, $admin->fresh() ?? $admin, edit: false);
    }

    /** What is about to be created, priced — and the one tap that creates it. */
    public function preview(BotContext $context, BotUser $admin, bool $edit): void
    {
        $w = $admin->meta['plan_wizard'] ?? [];
        $rate = (int) ($w['rate'] ?? 0);
        $rounding = (int) ($w['rounding'] ?? GbPricing::ROUNDINGS[0]);
        $vols = array_map('floatval', (array) ($w['vols'] ?? []));
        sort($vols);

        $lines = [];
        foreach ($vols as $gb) {
            $lines[] = '▫️ '.Num::persian(Ui::gb($gb)).' گیگ — '.Ui::toman(GbPricing::price($gb, $rate, $rounding));
        }
        $category = $context->tenant->categories()->find((int) ($w['category_id'] ?? 0));
        $panel = $context->tenant->panels()->find((int) ($w['panel_id'] ?? 0));
        array_push($lines,
            '',
            Ui::field('💵', 'هر گیگ', Ui::toman($rate)),
            Ui::field('🔢', 'گرد کردن', GbPricing::roundingLabel($rounding)),
            Ui::field('⏳', 'مدت', Plan::durationPhrase(self::hours($w))),
            Ui::field('🗂', 'دسته', Ui::label((string) ($category?->name ?? '—'), 40)),
            Ui::field('🖥', 'پنل', Ui::label((string) ($panel?->name ?? '—'), 40)),
            '',
            '✍️ برای قیمت دیگر، عدد تازهٔ هر گیگ را بفرستید.',
        );

        $kb = new InlineKeyboardMarkup()
            // The rate and rounding ride on the button: an older preview still on screen, tapped after
            // a new rate was typed, must not build at a price it never showed.
            ->addRow(new InlineKeyboardButton('✅ ساخت '.Num::persian((string) count($vols)).' پلن', callback_data: "pbgo:{$rate}:{$rounding}", style: Ui::CONFIRM))
            ->addRow(new InlineKeyboardButton('🔢 گرد کردن: '.GbPricing::roundingLabel($rounding), callback_data: 'pbround'))
            ->addRow(
                new InlineKeyboardButton('◀️ مرحله قبل', callback_data: 'wizback'),
                new InlineKeyboardButton('❌ لغو', callback_data: 'cancel'),
            );
        $text = Ui::screen('👁 پیش‌نمایش — '.self::TITLE, ...$lines);
        if ($edit) {
            $context->bot->editMessageText(text: $text, reply_markup: $kb);
            $context->bot->answerCallbackQuery();

            return;
        }
        $context->bot->sendMessage(text: $text, reply_markup: $kb);
    }

    /** `pbround` — the next rounding step, re-priced in place. */
    public function cycleRounding(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $admin = $context->user();
        $w = $admin->meta['plan_wizard'] ?? [];
        if (! $this->usable($w, needsDuration: true) || (int) ($w['rate'] ?? 0) <= 0) {
            $this->stale($context, true);

            return;
        }
        $w['rounding'] = GbPricing::nextRounding((int) ($w['rounding'] ?? GbPricing::ROUNDINGS[0]));
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['plan_wizard' => $w])]);
        $this->preview($context, $admin->fresh() ?? $admin, edit: true);
    }

    /** `pbgo:{rate}:{rounding}` — write every plan, then put the shelf in volume order. */
    public function create(BotContext $context, int $shownRate, int $shownRounding): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $admin = $context->user();
        $w = $admin->meta['plan_wizard'] ?? [];
        $rate = (int) ($w['rate'] ?? 0);
        if (! $this->usable($w, needsDuration: true) || $rate <= 0 || ((array) ($w['vols'] ?? [])) === []) {
            $this->stale($context, true);

            return;
        }
        if ($shownRate !== $rate || $shownRounding !== (int) ($w['rounding'] ?? GbPricing::ROUNDINGS[0])) {
            $context->bot->answerCallbackQuery(text: 'این پیش‌نمایش قدیمی است؛ قیمت عوض شده. دکمهٔ آخرین پیش‌نمایش را بزنید.', show_alert: true);

            return;
        }
        $category = $context->tenant->categories()->find((int) $w['category_id']);
        if (! $category) {
            $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
            $context->bot->answerCallbackQuery(text: 'دستهٔ این پلن‌ها در این فاصله حذف شده است؛ چیزی ساخته نشد.', show_alert: true);

            return;
        }

        // A double tap would build the whole batch twice; one claim per preview message.
        $claim = 'planbatch:'.$context->tenant->id.':'.(int) $context->bot->chatId().':'.(int) $context->bot->messageId();
        if (! Cache::add($claim, true, now()->addDay())) {
            $context->bot->answerCallbackQuery(text: 'این پلن‌ها قبلاً با همین تأیید ساخته شده‌اند.', show_alert: true);

            return;
        }

        $rounding = (int) ($w['rounding'] ?? GbPricing::ROUNDINGS[0]);
        // Re-checked at the write: the shelf may have gained one of these volumes since the picker.
        $taken = $this->takenVolumes($context, $w);
        $vols = array_values(array_filter(array_map('floatval', (array) $w['vols']), fn ($gb) => ! isset($taken[self::key($gb)])));
        sort($vols);
        $skipped = count((array) $w['vols']) - count($vols);

        $made = [];
        try {
            DB::transaction(function () use ($context, $admin, $w, $category, $vols, $rate, $rounding, &$made): void {
                $screen = app(PlanScreen::class);
                foreach ($vols as $gb) {
                    [$plan] = $screen->createFromWizard($context, $w, $category, Num::persian(Ui::gb($gb)).' گیگ', $gb, GbPricing::price($gb, $rate, $rounding));
                    $made[] = $plan;
                }
                if ($made !== []) {
                    PlanOrder::sortByVolume($context->tenant->id, (int) $category->id, self::hours($w));
                    AuditLog::record($context->tenant->id, 'plans.batch_created', (int) $admin->telegram_id, $category, [
                        'rate' => $rate, 'rounding' => $rounding, 'plans' => array_map(fn (Plan $p) => $p->id, $made),
                    ]);
                }
            });
        } catch (Throwable $e) {
            Cache::forget($claim);
            report($e);
            $context->bot->answerCallbackQuery(text: 'ساخت پلن‌ها ممکن نشد؛ چیزی ذخیره نشد. دوباره امتحان کنید.', show_alert: true);

            return;
        }

        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);

        $lines = array_map(fn (Plan $p) => '▫️ '.$p->name.' — '.Ui::toman((int) $p->price_retail), $made);
        if ($skipped > 0) {
            $lines[] = '';
            $lines[] = '⚠️ '.Num::persian((string) $skipped).' حجم ساخته نشد، چون در این فاصله پلنی با همان حجم و مدت به این دسته اضافه شده بود.';
        }
        $lines[] = '';
        $lines[] = Ui::field('⏳', 'مدت', Plan::durationPhrase(self::hours($w)));
        $lines[] = '↕️ پلن‌های این مدت در دسته بر اساس حجم، از کم به زیاد مرتب شدند.';

        $context->bot->answerCallbackQuery(text: 'ساخته شد ✅');
        $context->bot->editMessageText(
            text: Ui::screen('✅ '.Num::persian((string) count($made)).' پلن ساخته شد', ...$lines),
            reply_markup: new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:plans')),
        );
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────────────

    /** A batch bag that has got as far as the category (and, when asked, the duration). */
    private function usable(mixed $w, bool $needsDuration = false): bool
    {
        if (! is_array($w) || empty($w['batch']) || empty($w['category_id'])) {
            return false;
        }

        return ! $needsDuration || array_key_exists('duration', $w) || (int) ($w['duration_h'] ?? 0) > 0;
    }

    private function stale(BotContext $context, bool $callback): void
    {
        $back = new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:plans'));
        if ($callback) {
            $context->bot->answerCallbackQuery(text: self::STALE, show_alert: true);

            return;
        }
        $context->bot->sendMessage(text: self::STALE, reply_markup: $back);
    }

    /** The batch's length in hours, as PlanScreen::createFromWizard will write it. */
    private static function hours(array $w): int
    {
        $h = (int) ($w['duration_h'] ?? 0);

        return $h > 0 ? $h : max(0, (int) ($w['duration'] ?? 30)) * 24;
    }

    /**
     * The capped volumes this category already sells at the batch's duration, keyed for lookup.
     *
     * @return array<string,float>
     */
    private function takenVolumes(BotContext $context, array $w): array
    {
        $hours = self::hours($w);
        $taken = [];
        foreach ($context->tenant->plans()->where('category_id', (int) ($w['category_id'] ?? 0))->get() as $p) {
            if ($p->durationHours() !== $hours) {
                continue;
            }
            // The stored volume, and whatever the name tells the customer: «۲۵ گیگ | بدون محدودیت
            // کاربر» saved as unlimited still reads as the 25 GB plan on the shelf.
            $volumes = PlanLabel::volumesInName((string) $p->name);
            if ((float) $p->data_limit_gb > 0) {
                $volumes[] = (float) $p->data_limit_gb;
            }
            foreach ($volumes as $gb) {
                $taken[self::key($gb)] = $gb;
            }
        }
        ksort($taken, SORT_NATURAL);

        return $taken;
    }

    private static function key(float|int $gb): string
    {
        return Ui::gb(round((float) $gb, 3));
    }

    /** «۱۰، ۲۰، ۳۰ گیگ» */
    private static function volumeList(array $vols): string
    {
        $vols = array_map('floatval', $vols);
        sort($vols);

        return implode('، ', array_map(fn ($gb) => Num::persian(Ui::gb($gb)), $vols)).' گیگ';
    }
}
