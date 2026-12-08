<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Support\OnboardingGate;
use App\Support\ShopRules;
use Throwable;

/**
 * The gate's one button — «✅ قوانین را می‌پذیرم» / «✅ بررسی و ادامه».
 *
 * Accepts the rules the customer was SHOWN (the version rides in the callback, so a button left on an
 * older screen cannot accept wording the customer never saw), checks everything else is met, and
 * hands back what they were on their way to. BotHandlers replays it — a /start payload through the
 * start route, a tap through SyntheticTap in a fresh message under this one — because both of those
 * live there.
 *
 * Refusing redraws the gate with the reason as an alert, so nothing is ever a silent «nothing
 * happened» after a tap.
 */
class GateScreen extends BotScreen
{
    /**
     * @return array{stage: string, start?: string, tap?: string}|null what to resume, or null when still stopped
     */
    public function confirm(BotContext $context, int $version): ?array
    {
        $user = $context->user();
        $tenant = $context->tenant;
        $stage = OnboardingGate::stageOf($user);

        if (! $this->guards->isAdmin($tenant, (int) $user->telegram_id) && ShopRules::pending($tenant, $user)) {
            // Accept exactly what was on the screen. A version that no longer matches means the
            // rules changed under the customer's thumb: they are shown the new wording, not told
            // they agreed to it.
            if ($version !== ShopRules::version($tenant)) {
                OnboardingGate::draw($context->bot, OnboardingGate::pending($context->bot, $tenant, $user, $stage),
                    'قوانین به‌روز شده است؛ لطفاً متن جدید را بخوانید و دوباره تأیید کنید.', $tenant);

                return null;
            }
            ShopRules::accept($user, $version, $tenant);
        }

        $pending = OnboardingGate::pending($context->bot, $tenant, $user, $stage);
        if (! $this->guards->isAdmin($tenant, (int) $user->telegram_id) && ! OnboardingGate::isClear($pending)) {
            OnboardingGate::draw($context->bot, $pending, 'هنوز همهٔ شرایط انجام نشده است.', $tenant);

            return null;
        }

        $resume = OnboardingGate::consume($user);

        // The gate message stays as the record of what was agreed, without its button: tapping it
        // again later would otherwise replay a journey that is already over.
        try {
            $context->bot->editMessageReplyMarkup(reply_markup: null);
        } catch (Throwable $e) {
            report($e);
        }
        $context->bot->answerCallbackQuery(text: '✅ ثبت شد؛ ادامه دهید.');

        return $resume;
    }
}
