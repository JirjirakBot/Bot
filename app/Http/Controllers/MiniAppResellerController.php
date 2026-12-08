<?php

namespace App\Http\Controllers;

use App\Bot\Kernel\BotContext;
use App\Bot\Screens\ResellerSelfScreen;
use App\Bot\Screens\TicketAdminScreen;
use App\Models\BotUser;
use App\Models\Reseller;
use App\Models\ResellerApplication;
use App\Models\ResellerApplicationQuestion;
use App\Models\Tenant;
use App\Support\Jalali;
use App\Support\MenuShortcuts;
use App\Support\Num;
use App\Support\PhoneGate;
use App\Support\PremiumEmoji;
use App\Support\ResellerApplications;
use App\Support\ResellerBotState;
use App\Support\ResellerProgram;
use App\Support\TelegramSender;
use App\Support\ResellerInfo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The mini app's reseller pages («🤝 نمایندگی»).
 *
 * Nothing here is a new rule or a new money path. Who may apply, what the form asks, how an answer is
 * read, what happens once it is filed, who the credit belongs to are ResellerApplications and ResellerSelfScreen — the same
 * methods the bot's screens call. Reseller credit, which the bot only lets be paid through its card, gateway
 * and crypto rails, is handed to the bot instead of being invoiced here.
 */
class MiniAppResellerController extends MiniAppInfoController
{
    /** The longest message to the shop's admin — Ticket::post keeps this much. */
    private const MESSAGE_MAX = 2000;

    // ── reseller ────────────────────────────────────────────────────────

    /** Where this customer stands as a reseller: not offered, can apply, pending, or approved. */
    public function reseller(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        return response()->json(['ok' => true] + $this->standing($tenant, $user));
    }

    /**
     * File the shop's application form, answered in one request.
     *
     * `answers` maps a question's id to its answer: the option's index (or its text) for a choice
     * question, text for a text question. A phone question is answered from the number on file; the
     * bot asks it with Telegram's contact button, which a web page does not have, so without a number
     * on file a required one is answered `needs_phone` and the customer shares it in the bot.
     */
    public function resellerApply(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        $lock = Cache::lock('miniapp:reseller:'.$user->id, 15);
        if (! $lock->get()) {
            return response()->json(['error' => 'درخواست قبلی شما در حال انجام است.', 'code' => 'busy'], 429);
        }

        try {
            $user = $user->fresh() ?? $user;
            if ($refusal = ResellerApplications::applyRefusal($tenant, $user)) {
                return response()->json(
                    ['error' => $refusal[1], 'code' => $refusal[0]] + ($refusal[0] === 'exists' ? $this->standing($tenant, $user) : []),
                    match ($refusal[0]) {
                        'off' => 403,
                        'exists' => 409,
                        default => 422,
                    },
                );
            }
            if ($phone = $this->phoneRefusal($tenant, $user, 'reseller')) {
                return $phone;
            }

            $filled = $this->fillForm($tenant, $user, $request->input('answers'));
            if ($filled instanceof JsonResponse) {
                return $filled;
            }

            $app = ResellerApplications::submit($tenant, $user, $filled);
            if ($app === null) {
                // The row-locked re-check inside submit(): a second tap that raced the first one.
                return response()->json(['error' => 'شما قبلاً درخواست داده‌اید.', 'code' => 'exists'] + $this->standing($tenant, $user->fresh() ?? $user), 409);
            }

            // Past the point of no return: the application is filed. What follows tells the admins (or
            // approves it on the spot) and must not turn a filed application into an error page.
            try {
                if ($bot = TelegramSender::bot($tenant)) {
                    ResellerApplications::afterFiled($bot, $app);
                }
            } catch (Throwable $e) {
                report($e);
            }
        } finally {
            $lock->release();
        }

        return response()->json(['ok' => true] + $this->standing($tenant, $user->fresh() ?? $user));
    }

    /** Take the pending application back. */
    public function resellerWithdraw(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        $lock = Cache::lock('miniapp:reseller:'.$user->id, 15);
        if (! $lock->get()) {
            return response()->json(['error' => 'درخواست قبلی شما در حال انجام است.', 'code' => 'busy'], 429);
        }

        try {
            $app = $this->pendingApplication($tenant, $user);
            if (! $app || ! ResellerApplications::withdraw($app)) {
                return response()->json(['error' => 'درخواست در انتظاری ندارید.', 'code' => 'none_pending'] + $this->standing($tenant, $user->fresh() ?? $user), 409);
            }
        } finally {
            $lock->release();
        }

        return response()->json(['ok' => true] + $this->standing($tenant, $user->fresh() ?? $user));
    }

    /**
     * A message to the shop's admin in the application's own conversation.
     *
     * The conversation is a ticket, and the bot lets the applicant write in it while the application
     * is undecided even with the shop's ticket queue switched off (SupportScreen::liveApplicationTicket)
     * — which is why this is not `ticketReply`, that refuses a switched-off queue. The admins are told
     * through the same announce() the bot uses, into the «🤝 نمایندگان» stream. The thread is read
     * with the ordinary `ticket` and `ticketPoll` endpoints, by the `ticketId` that `reseller` returns.
     */
    public function resellerMessage(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        $text = trim(self::text($request, 'text'));
        if ($text === '') {
            return response()->json(['error' => 'متن پیام خالی است.', 'code' => 'empty'], 422);
        }
        if (mb_strlen($text) > self::MESSAGE_MAX) {
            return response()->json(['error' => 'پیام حداکثر ۲۰۰۰ نویسه می‌تواند باشد.', 'code' => 'too_long'], 422);
        }

        $lock = Cache::lock('miniapp:reseller:'.$user->id, 15);
        if (! $lock->get()) {
            return response()->json(['error' => 'درخواست قبلی شما در حال انجام است.', 'code' => 'busy'], 429);
        }

        try {
            $app = $this->pendingApplication($tenant, $user);
            if (! $app) {
                return response()->json(['error' => 'درخواست در انتظاری ندارید.', 'code' => 'none_pending'], 409);
            }
            $ticket = ResellerApplications::ticketFor($app);
            $posted = $ticket->post('user', $text);

            try {
                if ($bot = TelegramSender::bot($tenant)) {
                    app(TicketAdminScreen::class)->announce(new BotContext($bot, $tenant), $ticket, $user, $text, $posted);
                }
            } catch (Throwable $e) {
                report($e);
            }
        } finally {
            $lock->release();
        }

        return response()->json(['ok' => true, 'ticketId' => (int) $ticket->id, 'messageId' => (int) $posted->id]);
    }

    /**
     * «💳 شارژ اعتبار»: validate the amount as the bot does, then hand the payment to the bot.
     *
     * No order is minted. The bot pays reseller credit as a wallet-style top-up (`wallet_topup` +
     * `reseller_credit`), and BuyScreen::pay refuses the wallet and reseller-credit rails for those —
     * only card, gateway and crypto take it, and each of those is a screen of the bot's. So the mini
     * app's wallet-only `checkoutPay` has no rail to pay it with, and a pending order it could never
     * pay would only linger. The answer is the amount, its limits and a link into the bot's reseller
     * menu, where «💳 شارژ اعتبار» is one tap away.
     */
    public function resellerCreditOrder(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        if (ResellerSelfScreen::creditResellerOf($tenant, $user) === null) {
            return response()->json(['error' => 'نمایندگی فعالی برای شما پیدا نشد.', 'code' => 'no_reseller'], 404);
        }

        $amount = Num::whole(self::text($request, 'amount'));
        if (ResellerSelfScreen::creditAmountRefused($amount)) {
            return response()->json(['error' => ResellerSelfScreen::creditAmountPrompt(), 'code' => 'amount'] + $this->creditLimits(), 422);
        }

        return response()->json([
            'ok' => true,
            'handoff' => true,
            'amount' => $amount,
            'botLink' => MenuShortcuts::link($tenant, 'reseller'),
            'note' => 'پرداخت شارژ اعتبار نمایندگی از داخل ربات انجام می‌شود: «💳 شارژ اعتبار» را بزنید و همین مبلغ را انتخاب کنید.',
        ] + $this->creditLimits());
    }

    /** @return array{creditMin:int, creditMax:int, creditSteps:list<int>} */
    private function creditLimits(): array
    {
        return [
            'creditMin' => ResellerSelfScreen::CREDIT_MIN,
            'creditMax' => ResellerSelfScreen::CREDIT_MAX,
            'creditSteps' => ResellerSelfScreen::CREDIT_STEPS,
        ];
    }

    /**
     * Where this customer stands, for every reseller endpoint to answer with.
     *
     * @return array<string, mixed>
     */
    private function standing(Tenant $tenant, BotUser $user): array
    {
        // Another shop's reseller row, or a reseller's own sub-bot, has no reseller pages.
        $reseller = $tenant->type === 'reseller' ? null : $user->reseller;
        $mine = $reseller !== null && (int) $reseller->parent_tenant_id === (int) $tenant->id;

        if ($mine && $reseller->status === 'pending') {
            return ['state' => 'pending', 'offered' => true] + $this->pendingView($reseller);
        }
        if ($mine && $reseller->status === 'active') {
            return ['state' => 'approved', 'offered' => true] + $this->approvedView($tenant, $user, $reseller);
        }
        if ($mine) {
            // Suspended or switched off: the bot says exactly this and offers nothing.
            return ['state' => 'inactive', 'offered' => true, 'text' => 'نمایندگی شما غیرفعال است.'];
        }
        if (! ResellerApplications::open($tenant)) {
            return ['state' => 'not_offered', 'offered' => false];
        }

        return ['state' => 'can_apply', 'offered' => true] + $this->applyView($tenant, $user);
    }

    /** @return array<string, mixed> */
    private function applyView(Tenant $tenant, BotUser $user): array
    {
        $last = ResellerApplications::latest($tenant, $user);
        $refusal = ResellerApplications::applyRefusal($tenant, $user);
        $blocker = match ($refusal[0] ?? null) {
            'blocked' => ['code' => 'blocked', 'text' => $last ? ResellerApplications::blockedText($last) : $refusal[1]],
            'ineligible' => ['code' => 'ineligible', 'text' => (string) ResellerApplications::ineligibility($tenant, $user)],
            default => null,
        };

        $questions = ResellerApplications::activeQuestions($tenant);
        $phoneQuestion = $questions->firstWhere('type', ResellerApplicationQuestion::PHONE);

        return [
            'intro' => PremiumEmoji::strip(ResellerProgram::introText($tenant)),
            'blocker' => $blocker,
            'canApply' => $refusal === null,
            'questions' => $questions->map(fn (ResellerApplicationQuestion $q) => [
                'id' => (int) $q->id,
                'key' => $q->key,
                'label' => PremiumEmoji::strip((string) $q->label),
                'type' => $q->type,
                'options' => $q->type === ResellerApplicationQuestion::CHOICE ? array_map(fn ($o) => PremiumEmoji::strip($o), $q->choices()) : [],
                'required' => (bool) $q->is_required,
            ])->values()->all(),
            'phoneOnFile' => (bool) $user->phone,
            // The applicant's own number, to show in the form's phone question — never anyone else's.
            'phoneNumber' => $user->phone ?: null,
            // The one thing a web page cannot do: only the bot has the contact button.
            'needsPhone' => $phoneQuestion !== null && (bool) $phoneQuestion->is_required && ! $user->phone,
            'phone' => PhoneGate::owedFor($tenant, $user, 'reseller') ? PhoneGate::miniAppPayload($tenant) : null,
            'botLink' => MenuShortcuts::link($tenant, 'reseller'),
            'answerMax' => ResellerApplications::ANSWER_MAX,
        ];
    }

    /** @return array<string, mixed> */
    private function pendingView(Reseller $reseller): array
    {
        $app = ResellerApplications::forPendingReseller($reseller);
        $ticket = $app?->ticket_id ? $app->ticket()->first() : null;

        return [
            'application' => $app === null ? null : [
                'id' => (int) $app->id,
                'at' => $app->created_at?->toIso8601String(),
                'atJ' => Jalali::date($app->created_at),
            ],
            'chat' => [
                'ticketId' => $ticket?->id ? (int) $ticket->id : null,
                // `pending` is what Ticket::post() writes when the SHOP spoke last.
                'adminReplied' => $ticket?->status === 'pending',
                'messageMax' => self::MESSAGE_MAX,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function approvedView(Tenant $tenant, BotUser $user, Reseller $reseller): array
    {
        $credit = (int) $reseller->credit;
        $bots = $reseller->liveBots()->orderBy('id')->get();
        $level = $reseller->priceLevel;

        return [
            'credit' => $credit,
            'spendable' => $credit - $reseller->creditFloor(),
            'tier' => ['code' => (string) $reseller->tier, 'label' => $reseller->tierLabel(), 'advanced' => $reseller->isAdvanced()],
            'creditCeiling' => $reseller->isAdvanced() ? (int) $reseller->credit_ceiling : null,
            'expiresAt' => $reseller->isAdvanced() ? $reseller->expires_at?->toIso8601String() : null,
            'expiresAtJ' => $reseller->isAdvanced() && $reseller->expires_at ? Jalali::date($reseller->expires_at) : null,
            'expired' => $reseller->isExpired(),
            'trading' => $reseller->isTrading(),
            'monthlyMin' => (int) $reseller->monthly_min,
            'discount' => ['percent' => (float) $reseller->discount_percent, 'label' => $reseller->discountLabel()],
            // The price list that prices them — only while they are trading (a lapsed N2 buys at retail).
            'priceLevel' => $reseller->isTrading() && $level ? ['name' => PremiumEmoji::strip((string) $level->name), 'perGb' => (int) $level->price_per_gb] : null,
            'capabilities' => array_map(fn (array $c) => ['label' => $c[0], 'on' => (bool) $c[1], 'detail' => $c[2]], ResellerInfo::capabilities($reseller)),
            'subBots' => [
                'offered' => $reseller->maxBots() > 0,
                'count' => $bots->count(),
                'max' => $reseller->maxBots(),
                'canAdd' => $reseller->canAddBot(),
                'bots' => $bots->map(fn (Tenant $bot) => [
                    'id' => (int) $bot->id,
                    'username' => $bot->bot_username,
                    'state' => $bot->resellerBotState($reseller),
                    'stateLabel' => ResellerBotState::label($bot->resellerBotState($reseller)),
                ])->all(),
                'botLink' => MenuShortcuts::link($tenant, 'reseller'),
            ],
            'canTopUp' => ResellerSelfScreen::creditResellerOf($tenant, $user) !== null,
        ] + $this->creditLimits();
    }

    /** The pending application of THIS customer in THIS shop — the bot's own lookup, as a method of the caller. */
    private function pendingApplication(Tenant $tenant, BotUser $user): ?ResellerApplication
    {
        $reseller = $user->reseller;

        return $reseller && $reseller->status === 'pending' && (int) $reseller->parent_tenant_id === (int) $tenant->id
            ? ResellerApplications::forPendingReseller($reseller)
            : null;
    }

    /**
     * The form's answers in the shape submit() keeps, or the refusal that stopped it.
     *
     * Walks the active questions in the owner's order, as the bot asks them: a question the one rule
     * between questions skips is not asked, a required one must be answered, a choice must be one of
     * its options and a text is cleaned and clipped the way the bot's typed answers are.
     *
     * @return list<array{key:?string, q:string, a:?string}>|JsonResponse
     */
    private function fillForm(Tenant $tenant, BotUser $user, mixed $raw): array|JsonResponse
    {
        $given = is_array($raw) ? $raw : [];
        $answers = [];
        $collected = [];

        foreach (ResellerApplications::activeQuestions($tenant) as $question) {
            if (ResellerApplications::skipsQuestion($question, $answers)) {
                continue;
            }

            $value = $given[(string) $question->id] ?? null;
            $answer = null;
            $option = null;

            if ($question->type === ResellerApplicationQuestion::PHONE) {
                // The number the shop already holds, as the bot answers it without asking.
                if ($user->phone) {
                    $answer = (string) $user->phone;
                } elseif ($question->is_required) {
                    return response()->json([
                        'error' => 'برای ثبت این درخواست شمارهٔ شما لازم است؛ آن را با دکمهٔ «📱 ارسال شمارهٔ من» از داخل ربات بفرستید.',
                        'code' => 'needs_phone',
                        'question' => (int) $question->id,
                        'botLink' => MenuShortcuts::link($tenant, 'reseller'),
                    ], 422);
                }
            } elseif ($question->type === ResellerApplicationQuestion::CHOICE) {
                if (is_int($value) || (is_string($value) && ctype_digit($value))) {
                    $option = (int) $value;
                    $answer = ResellerApplications::choiceAt($question, $option);
                } elseif (is_string($value) && $value !== '') {
                    $found = array_search($value, $question->choices(), true);
                    $option = $found === false ? null : (int) $found;
                    $answer = $option === null ? null : ResellerApplications::choiceAt($question, $option);
                }
                $answered = $value !== null && $value !== '';
                if ($answered && $answer === null) {
                    return response()->json(['error' => ResellerApplications::OPTION_GONE, 'code' => 'bad_option', 'question' => (int) $question->id], 422);
                }
            } else {
                $answer = is_string($value) || is_int($value) ? ResellerApplications::cleanAnswer((string) $value) : '';
                $answer = $answer === '' ? null : $answer;
            }

            if ($answer === null && $question->is_required) {
                return response()->json(['error' => ResellerApplications::REQUIRED, 'code' => 'required', 'question' => (int) $question->id], 422);
            }

            $answers[(string) $question->id] = ['key' => $question->key, 'q' => (string) $question->label, 'a' => $answer, 'o' => $option];
            $collected[] = ['key' => $question->key, 'q' => (string) $question->label, 'a' => $answer];
        }

        return $collected;
    }
}
