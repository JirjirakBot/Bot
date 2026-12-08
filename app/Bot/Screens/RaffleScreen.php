<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Raffle;
use App\Models\Tenant;
use App\Services\RaffleService;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\OnboardingGate;
use Throwable;

/**
 * «🎟 شرکت در قرعه‌کشی» — the button under a raffle's announcement.
 *
 * Answered as an alert rather than by replacing the message: the announcement IS the message the
 * button sits on, and drawing over it would take the prizes and the deadline off the customer's
 * screen at the moment they joined because of them.
 *
 * Every rule is checked on the tap, not only when the announcement went out — the button stays in
 * the chat after the raffle closes, and a customer whose service has since expired is not the
 * customer the seller invited.
 */
class RaffleScreen extends BotScreen
{
    /**
     * The round a tap on this raffle's button means.
     *
     * A nightly raffle's announcement from last night still sits in the chat. Its round is drawn,
     * and tonight's is the one that button means — so a drawn round hands the tap to the round it
     * opened (bounded, in case a chain was ever edited by hand into a loop). The mini app asks the
     * same question for a raffle id it was handed, so the two cannot disagree about the round.
     */
    public static function currentRound(Tenant $tenant, Raffle $raffle): Raffle
    {
        for ($hops = 0; $hops < 60 && $raffle->status === Raffle::DRAWN && $raffle->next_round_id !== null; $hops++) {
            $next = Raffle::where('tenant_id', $tenant->id)->find($raffle->next_round_id);
            if (! $next) {
                break;
            }
            $raffle = $next;
        }

        return $raffle;
    }

    public function join(BotContext $context, int $raffleId): void
    {
        $raffle = Raffle::where('tenant_id', $context->tenant->id)->find($raffleId);
        if (! $raffle) {
            $context->bot->answerCallbackQuery(text: 'این قرعه‌کشی دیگر وجود ندارد.', show_alert: true);

            return;
        }

        $raffle = self::currentRound($context->tenant, $raffle);

        $service = app(RaffleService::class);
        $user = $context->user();

        // A raffle hands out prizes — a free service among them — so the shop's rules and forced-join
        // channels come first, as they do for a trial or the membership gift. The gate goes out as a
        // NEW message: the announcement this button sits on keeps its prizes and its deadline, and
        // «✅ بررسی و ادامه» replays this tap once the customer is through.
        if (! $this->guards->isAdmin($context->tenant, (int) $user->telegram_id)) {
            $pending = OnboardingGate::pending($context->bot, $context->tenant, $user, OnboardingGate::BUY);
            if (! OnboardingGate::isClear($pending)) {
                OnboardingGate::remember($user, OnboardingGate::BUY, ['tap' => "rafjoin:{$raffle->id}"]);
                try {
                    $context->bot->sendMessage(text: OnboardingGate::text($pending, tenant: $context->tenant), reply_markup: OnboardingGate::keyboard($pending, $context->tenant));
                } catch (Throwable $e) {
                    report($e);
                }
                $context->bot->answerCallbackQuery(text: 'برای شرکت در قرعه‌کشی، اول شرایط فروشگاه را در پیام پایین انجام دهید.', show_alert: true);

                return;
            }
        }

        if (($why = $service->refusal($raffle, $user, $context->bot)) !== null) {
            $context->bot->answerCallbackQuery(text: $why, show_alert: true);

            return;
        }

        $new = $service->join($raffle, $user);
        $count = $raffle->entries()->count();

        $context->bot->answerCallbackQuery(
            text: ($new ? '✅ در قرعه‌کشی «'.$raffle->title.'» ثبت‌نام شدید.' : 'شما قبلاً در این قرعه‌کشی ثبت‌نام کرده‌اید.')
                ."\n👥 تا الان ".Num::persian((string) $count).' نفر شرکت کرده‌اند.'
                .($raffle->ends_at ? "\n⏰ قرعه‌کشی: ".Jalali::dateTime($raffle->ends_at) : '')
                ."\n\nنتیجه همین‌جا به شما اعلام می‌شود.",
            show_alert: true,
        );
    }
}
