<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\Panel;
use App\Models\Plan;
use App\Support\ResetStrategy;
use App\Support\Ui;
use Illuminate\Support\Collection;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🔁 نوع ریست حجم» — the inline picker on a VPN plan's card, and its step in the create wizard.
 *
 * Offers only the cycles EVERY server behind the plan can run (ResetStrategy::supportedByAll), and
 * says so when that is none of them — a «ماهانه» the panel ignores is a promise the seller makes
 * and the panel breaks. «♾ بدون ریست» is always there, so a plan can always be put back.
 */
class PlanResetScreen extends BotScreen
{
    public function picker(BotContext $context, int $planId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $plan = $this->plan($context, $planId);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $panels = $this->panelsOf($plan);
        $allowed = $this->allowed($panels);
        $current = ResetStrategy::of($plan);

        $kb = new InlineKeyboardMarkup;
        foreach (array_merge([ResetStrategy::NONE], $allowed) as $key) {
            $on = ($current ?? ResetStrategy::NONE) === $key;
            $kb->addRow(new InlineKeyboardButton(
                ($on ? '✅ ' : '').ResetStrategy::LABELS[$key],
                callback_data: "pdresetset:{$plan->id}:{$key}",
            ));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "aplan:{$plan->id}"));

        $context->bot->editMessageText(
            text: "🔁 نوع ریست حجم پلن «{$plan->name}»\n".Ui::RULE."\n"
                ."حجم سرویس هر چند وقت یک‌بار دوباره پر شود؟ (مثلاً «۵۰ گیگ ماهانه» روی پلن سه‌ماهه)\n\n"
                .'فعلاً: '.ResetStrategy::label($current)."\n\n"
                .$this->capabilityNote($panels, $allowed),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function set(BotContext $context, int $planId, string $key): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $plan = $this->plan($context, $planId);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        // Re-asked on the tap: the button may be from before a location on a panel that cannot run
        // this cycle was added to the plan, and a hand-made callback can name anything at all.
        if ($key !== ResetStrategy::NONE && ! in_array($key, $this->allowed($this->panelsOf($plan)), true)) {
            $context->bot->answerCallbackQuery(text: 'سرورهای این پلن این نوع ریست را پشتیبانی نمی‌کنند؛ چیزی تغییر نکرد.', show_alert: true);
            $this->picker($context, $plan->id);

            return;
        }

        $plan->update(['data_reset' => ResetStrategy::normalize($key)]);
        $context->bot->answerCallbackQuery(text: 'ذخیره شد ✅');
        app(PlanScreen::class)->detail($context, $plan->id);
    }

    /**
     * «🔁 ریست حجم: ماهانه» on the plan card, with the servers that will not honour it named.
     */
    public function cardLine(Plan $plan): string
    {
        $current = ResetStrategy::of($plan);
        if ($current === null) {
            return '🔁 ریست حجم: '.ResetStrategy::label(null)."\n";
        }
        $ignoring = ResetStrategy::ignoringNames($this->panelsOf($plan), $current);

        return '🔁 ریست حجم: '.ResetStrategy::label($current)
            .($ignoring !== [] ? ' ⚠️ روی '.implode('، ', $ignoring).' اعمال نمی‌شود' : '')."\n";
    }

    // ── the create wizard's step ─────────────────────────────────────────────────────────────

    /**
     * Draw the reset step after «اتصال هم‌زمان», or report false to go straight to the price.
     *
     * Skipped for an unlimited plan (nothing to refill) and for a panel that can run no cycle — a
     * step whose only answer is «بدون ریست» is a tap the seller should not have to make.
     *
     * @param  array<string,mixed>  $w  the wizard bag
     */
    public function offerInWizard(BotContext $context, BotUser $admin, array $w): bool
    {
        if ((float) ($w['gb'] ?? 0) <= 0) {
            return false;
        }
        $panel = $context->tenant->panels()->find((int) ($w['panel_id'] ?? 0));
        $allowed = $panel ? $this->allowed(collect([$panel])) : [];
        if ($allowed === []) {
            return false;
        }

        // The answer is a button, but the step is ARMED all the same (as `plandurunit` is): a seller
        // who types instead is shown the buttons again rather than dropped out of the wizard, and a
        // cancel here still asks before throwing away everything typed so far.
        $this->wizard->arm($admin, 'planreset');

        $kb = new InlineKeyboardMarkup;
        foreach (array_merge([ResetStrategy::NONE], $allowed) as $key) {
            $kb->addRow(new InlineKeyboardButton(ResetStrategy::LABELS[$key], callback_data: "pwreset:{$key}"));
        }
        $kb->addRow(
            new InlineKeyboardButton('◀️ مرحله قبل', callback_data: 'wizback'),
            new InlineKeyboardButton('❌ لغو', callback_data: 'cancel'),
        );

        $context->bot->sendMessage(
            text: "📦 پلن جدید\n🔁 نوع ریست حجم\nحجم هر سرویسِ این پلن هر چند وقت یک‌بار دوباره پر شود؟\n\n"
                .'اگر نمی‌دانید، «بدون ریست» را بزنید؛ بعداً از صفحهٔ پلن هم قابل تغییر است.'
                .$this->versionNote(collect([$panel])),
            reply_markup: $kb,
        );

        return true;
    }

    /** TextRouter: 'planreset' — something typed where a button was expected; show them again. */
    public function typed(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'catalog')) {
            return;
        }
        $w = $admin->meta['plan_wizard'] ?? [];
        if (! is_array($w) || ! $this->offerInWizard($context, $admin, $w)) {
            // The panel lost its ability to run a cycle in between — nothing to choose, so go on.
            app(PlanScreen::class)->askPrice($context, $admin->fresh() ?? $admin, is_array($w) ? $w : []);
        }
    }

    public function wizardPick(BotContext $context, string $key): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $admin = $context->user();
        $w = $admin->meta['plan_wizard'] ?? null;

        // A reset button from a wizard that has since been finished or cancelled: nothing to add to.
        if (! is_array($w) || ! PlanScreen::named($w) || empty($w['category_id'])) {
            $context->bot->answerCallbackQuery(text: 'این مرحله دیگر معتبر نیست؛ ساخت پلن را از ابتدا شروع کنید.', show_alert: true);

            return;
        }
        $panel = $context->tenant->panels()->find((int) ($w['panel_id'] ?? 0));
        if ($key !== ResetStrategy::NONE && ! in_array($key, $panel ? $this->allowed(collect([$panel])) : [], true)) {
            $context->bot->answerCallbackQuery(text: 'این پنل این نوع ریست را پشتیبانی نمی‌کند.', show_alert: true);

            return;
        }

        $w['data_reset'] = ResetStrategy::normalize($key);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['plan_wizard' => $w])]);
        app(PlanScreen::class)->askPrice($context, $admin->fresh() ?? $admin, $w, edit: true);
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────────────

    /** @param  Collection<int,Panel>  $panels
     * @return list<string> */
    private function allowed(Collection $panels): array
    {
        // A plan with no server yet: every cycle is offered, and the card will name any server added
        // later that cannot run the one chosen.
        return $panels->isEmpty() ? ResetStrategy::PERIODIC : ResetStrategy::supportedByAll($panels);
    }

    /** @param  Collection<int,Panel>  $panels
     * @param  list<string>  $allowed */
    private function capabilityNote(Collection $panels, array $allowed): string
    {
        if ($panels->isEmpty()) {
            return 'ℹ️ این پلن هنوز لوکیشنی ندارد؛ پس از افزودن لوکیشن، اگر سروری این نوع ریست را پشتیبانی نکند روی صفحهٔ پلن گفته می‌شود.';
        }
        $names = $panels->pluck('name')->implode('، ');
        if ($allowed === []) {
            return "⚠️ سرورهای این پلن ({$names}) ریست دوره‌ای حجم را پشتیبانی نمی‌کنند؛ فقط «بدون ریست» ممکن است.\n"
                .'(پشتیبانی: Marzban، Marzneshin، Rebecca، PasarGuard، Hiddify، Ovira و 3x-ui نسخهٔ ۳.۷ به بالا)';
        }
        $missing = array_diff(ResetStrategy::PERIODIC, $allowed);

        return "✅ سرورهای این پلن ({$names}) این گزینه‌ها را پشتیبانی می‌کنند."
            .($missing !== [] ? "\nℹ️ ".implode('، ', array_map(fn ($k) => ResetStrategy::LABELS[$k], $missing)).' روی این سرورها ممکن نیست.' : '')
            .$this->versionNote($panels);
    }

    /** @param  Collection<int,Panel|null>  $panels */
    private function versionNote(Collection $panels): string
    {
        return $panels->filter()->contains(fn (Panel $p) => $p->type === '3x-ui')
            ? "\nℹ️ روی 3x-ui فقط نسخهٔ ۳.۷ به بالا ریست را اجرا می‌کند؛ نسخهٔ قدیمی‌تر آن را نادیده می‌گیرد."
            : '';
    }

    /** @return Collection<int,Panel> the distinct servers this plan sells on */
    private function panelsOf(Plan $plan): Collection
    {
        return $plan->locations()->with('panel')->get()->pluck('panel')->filter()->unique('id')->values();
    }

    private function plan(BotContext $context, int $id): ?Plan
    {
        return $context->tenant->plans()->where('is_manual', false)->find($id);
    }
}
