<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\Num;
use App\Support\ReferralRewards;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «پاداش معرف» — what a referrer actually receives.
 *
 * This was a two-way toggle (cash ↔ free days) sitting among the shop's numbers, and a toggle is the
 * wrong control the moment there is a third option: a seller cycling a button to find «حجم» would
 * pass through modes their shop is briefly paying out in. So it is a picker, on its own screen, with
 * the amount for the CHOSEN mode next to it — the two are one decision and were two screens apart.
 *
 * Every mode except cash can fail to be deliverable — no live service to extend, a plan that has been
 * deleted — and each falls back to cash rather than paying nothing (see OrderService::rewardReferrer).
 * That is stated on the screen, because a seller who sets «۵ گیگ» and sees a wallet credit in the
 * ledger would otherwise think the setting was ignored.
 */
class ReferralRewardScreen extends BotScreen
{
    /** mode => [label, what it needs, which value button to draw]. */
    public const MODES = [
        'wallet' => ['💰 پول به کیف پول', 'مبلغ پاداش', 'setval:referral_reward'],
        'days' => ['📅 روز رایگان روی سرویس', 'تعداد روز', 'setval:referral_reward_days'],
        'volume' => ['📊 حجم هدیه روی سرویس', 'مقدار حجم (گیگ)', 'setval:referral_reward_gb'],
        'config' => ['📦 یک سرویس رایگان', 'پلن هدیه', 'refplan'],
    ];

    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }

        $b = $context->tenant->branding ?? [];
        $mode = self::modeOf($context->tenant->branding ?? []);

        $kb = InlineKeyboardMarkup::make();
        foreach (self::MODES as $key => [$label]) {
            $kb->addRow(InlineKeyboardButton::make(
                ($key === $mode ? '✅ ' : '').$label,
                callback_data: "refmodeset:{$key}",
                style: $key === $mode ? Ui::CONFIRM : null,
            ));
        }

        // Only the CHOSEN mode's value is offered. Four amount buttons on one screen is four numbers
        // a seller has to work out which of matters.
        [, $valueLabel, $valueCallback] = self::MODES[$mode];
        $kb->addRow(InlineKeyboardButton::make('✏️ '.$valueLabel, callback_data: $valueCallback, style: Ui::PRIMARY));
        // Separate from the purchase reward above: paid when the friend merely joins (ReferralRewards).
        $join = (int) ($b[ReferralRewards::JOIN_KEY] ?? 0);
        $kb->addRow(InlineKeyboardButton::make('👋 پاداش هر عضویت', callback_data: 'setval:'.ReferralRewards::JOIN_KEY));
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:referral'));

        $context->bot->editMessageText(
            text: Ui::screen(
                '🎁 پاداش معرف',
                'وقتی کسی با لینک دعوت یک مشتری، اولین خریدش را انجام دهد، معرف این را می‌گیرد:',
                '',
                Ui::field('⚙️', 'حالت فعلی', self::MODES[$mode][0]),
                Ui::field('🔢', $valueLabel, $this->valueOf($context, $mode)),
                '',
                'ℹ️ اگر پاداش انتخابی قابل پرداخت نباشد — مثلاً معرف سرویس فعالی برای افزودن حجم/روز نداشته باشد، '
                    .'یا پلن هدیه حذف شده باشد — همان مبلغ نقدی به کیف پولش واریز می‌شود تا پاداش از بین نرود.',
                '',
                Ui::field('👋', 'پاداش هر عضویت (بدون خرید)', $join > 0 ? Ui::toman($join) : 'خاموش'),
            ),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function setMode(BotContext $context, string $mode): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        if (! isset(self::MODES[$mode])) {
            $context->bot->answerCallbackQuery(text: 'حالت نامعتبر.', show_alert: true);

            return;
        }

        $context->tenant->update([
            'branding' => array_merge($context->tenant->branding ?? [], ['referral_reward_mode' => $mode]),
        ]);
        $context->tenant->refresh();

        $context->bot->answerCallbackQuery(text: self::MODES[$mode][0].' انتخاب شد ✅');
        $this->index($context);
    }

    /** Which plan a `config` reward hands out. A list, because it is one choice among the shop's own. */
    public function planPicker(BotContext $context, int $page = 0): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }

        $current = (int) ($context->tenant->branding['referral_reward_plan_id'] ?? 0);
        $plans = Plan::where('tenant_id', $context->tenant->id)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->limit(30)
            ->get();

        $kb = InlineKeyboardMarkup::make();
        foreach ($plans as $plan) {
            $kb->addRow(InlineKeyboardButton::make(
                (($current === (int) $plan->id) ? '✅ ' : '').$plan->name,
                callback_data: "refplanset:{$plan->id}",
                style: $current === (int) $plan->id ? Ui::CONFIRM : null,
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:refreward'));

        $lines = ['کدام پلن به‌عنوان سرویس هدیهٔ معرف ساخته شود؟'];
        if ($plans->isEmpty()) {
            $lines[] = '';
            $lines[] = 'هیچ پلن فعالی ندارید. ابتدا از «📦 پلن‌ها» یک پلن بسازید.';
        } else {
            $lines[] = '';
            $lines[] = 'ℹ️ لوکیشن خودکار انتخاب می‌شود — همان‌طور که در خرید عادی.';
            $lines[] = 'اگر این پلن بعداً حذف یا غیرفعال شود، پاداش به‌شکل نقدی پرداخت می‌شود.';
        }

        $context->bot->editMessageText(text: Ui::screen('📦 پلن هدیهٔ معرف', ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function setPlan(BotContext $context, int $planId): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        // A plan id from callback data addresses tenant data, so it is never taken on trust.
        $plan = Plan::where('tenant_id', $context->tenant->id)->whereKey($planId)->first();
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'پلن یافت نشد.', show_alert: true);

            return;
        }

        $context->tenant->update([
            'branding' => array_merge($context->tenant->branding ?? [], ['referral_reward_plan_id' => $plan->id]),
        ]);
        $context->tenant->refresh();

        $context->bot->answerCallbackQuery(text: 'پلن «'.$plan->name.'» انتخاب شد ✅');
        $this->index($context);
    }

    /** The stored mode, defaulting to cash and refusing anything this screen cannot draw. */
    public static function modeOf(array $branding): string
    {
        $mode = (string) ($branding['referral_reward_mode'] ?? 'wallet');

        return isset(self::MODES[$mode]) ? $mode : 'wallet';
    }

    /**
     * What a CUSTOMER is promised — the `{reward}` token on «دعوت دوستان».
     *
     * The invite screen used to build this itself, and it only knew two of the four ways a shop can
     * pay a referral: a percentage, or a Toman amount. So a shop rewarding «۱۰ گیگ حجم هدیه» told
     * every one of its customers that «۲۰,۰۰۰ تومان به کیف پول شما اضافه می‌شود» — the default cash
     * figure, which that shop had never set and was never going to pay. The seller's only way out
     * was to overwrite the whole invite text by hand, which is how they end up with two texts on one
     * screen and no idea which is which.
     *
     * The cash figure is the FALLBACK here for the same reason it is the fallback in
     * OrderService::rewardReferrer(): a free-days reward cannot be delivered to a referrer with no
     * live service, so cash is what they actually receive. A mode whose value the seller has not set
     * pays cash too, and says so.
     */
    public static function rewardForCustomer(Tenant $tenant): string
    {
        $terms = self::purchaseRewardTerms($tenant);

        return $terms['service'] ?? ($terms['percent'] > 0
            ? Num::persian((string) $terms['percent']).($terms['recurring'] ? '٪ از مبلغ هر خرید و تمدید او' : '٪ از مبلغ خرید اول او')
            : Ui::toman($terms['flat']));
    }

    /** @return array{percent:int, flat:int, recurring:bool, minimum:int, mode:string, service:?string} */
    public static function purchaseRewardTerms(Tenant $tenant): array
    {
        $b = $tenant->branding ?? [];
        $mode = self::modeOf($b);
        $service = match ($mode) {
            'days' => (int) ($b['referral_reward_days'] ?? 0) > 0
                ? Num::persian((string) (int) $b['referral_reward_days']).' روز اشتراک رایگان'
                : null,
            'volume' => (int) ($b['referral_reward_gb'] ?? 0) > 0
                ? Num::persian((string) (int) $b['referral_reward_gb']).' گیگ حجم رایگان'
                : null,
            'config' => ($plan = Plan::where('tenant_id', $tenant->id)
                ->whereKey((int) ($b['referral_reward_plan_id'] ?? 0))->where('is_active', true)->first())
                    ? 'سرویس رایگان «'.Ui::label((string) $plan->name, 30).'»'
                    : null,
            default => null,
        };

        return [
            'percent' => (int) ($b['referral_percent'] ?? 0),
            'flat' => (int) ($b['referral_reward'] ?? 20000),
            'recurring' => ReferralRewards::paysRecurringPercent($b),
            'minimum' => (int) ($b['referral_min_purchase'] ?? 0),
            'mode' => $mode,
            'service' => $service,
        ];
    }

    /** The chosen mode's value, as a seller reads it. */
    private function valueOf(BotContext $context, string $mode): string
    {
        $b = $context->tenant->branding ?? [];

        return match ($mode) {
            'days' => (int) ($b['referral_reward_days'] ?? 0) > 0
                ? Num::persian((string) (int) $b['referral_reward_days']).' روز'
                : '⚠️ تعیین نشده',
            'volume' => (int) ($b['referral_reward_gb'] ?? 0) > 0
                ? Num::persian((string) (int) $b['referral_reward_gb']).' گیگ'
                : '⚠️ تعیین نشده',
            'config' => ($plan = Plan::where('tenant_id', $context->tenant->id)
                ->whereKey((int) ($b['referral_reward_plan_id'] ?? 0))->first())
                    ? $plan->name.($plan->is_active ? '' : ' ⚠️ غیرفعال')
                    : '⚠️ انتخاب نشده',
            default => Ui::toman((int) ($b['referral_reward'] ?? 20000)),
        };
    }
}
