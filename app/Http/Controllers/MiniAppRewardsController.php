<?php

namespace App\Http\Controllers;

use App\Bot\Screens\InviteScreen;
use App\Bot\Screens\LotteryScreen;
use App\Bot\Screens\RaffleScreen;
use App\Bot\Screens\ReferralRewardScreen;
use App\Bot\Screens\TrialScreenCustomer;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Raffle;
use App\Models\RaffleEntry;
use App\Models\Tenant;
use App\Services\RaffleService;
use App\Support\BuyGate;
use App\Support\FairLottery;
use App\Support\Jalali;
use App\Support\MainMenuLayout;
use App\Support\MiniAppBiometric;
use App\Support\Num;
use App\Support\PlanStock;
use App\Support\PremiumEmoji;
use App\Support\RafflePrize;
use App\Support\ReferralGift;
use App\Support\TelegramSender;
use App\Support\TrialPolicy;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * The mini app's «rewards» area (v2): everything the shop hands out for free, and the programmes a
 * customer earns from — the free test, the wheel, raffles and the referral page.
 *
 * These flows give away value (a trial service, wallet credit, a discount code), so the once-only and
 * cooldown rules ARE the feature. Nothing here decides them: each endpoint calls the bot's own
 * context-free method — TrialScreenCustomer::claimFor, LotteryScreen::spinFor,
 * RaffleService::join — and only
 * translates its answer into JSON. Where the bot method used to mix the decision with Telegram
 * messaging, the decision was moved out and the bot now calls it too.
 *
 * Reads never change anything and never make a Telegram call. Writes take a per-customer lock so a
 * repeated tap answers 429 instead of racing, and the ones that hand something out stand behind the
 * same doors the bot puts in front of them (the invite-only door, the shop's rules and channels, the
 * phone number).
 */
class MiniAppRewardsController extends MiniAppController
{
    private const PER_PAGE = 20;

    // ── shared pieces ───────────────────────────────────────────────────

    private function busy(): JsonResponse
    {
        return response()->json(['error' => 'درخواست قبلی شما در حال انجام است.'], 429);
    }

    /** A request's `page`, Persian digits included, clamped to something a query can offset by. */
    private static function pageNumber(Request $request): int
    {
        return min(10000, max(0, (int) Num::normalize(self::text($request, 'page'))));
    }

    /** A positive id from the request, or null — Persian digits accepted, anything else refused. */
    private static function id(Request $request, string $key): ?int
    {
        $raw = Num::normalize(trim((string) self::text($request, $key)));

        return ctype_digit($raw) && strlen($raw) <= 12 && (int) $raw > 0 ? (int) $raw : null;
    }

    /** @return array{at: ?string, label: string} */
    private static function when(?CarbonInterface $at): array
    {
        return ['at' => $at?->toIso8601String(), 'label' => $at ? Jalali::dateTime($at) : '—'];
    }

    // ── free trial (row 1) ──────────────────────────────────────────────

    /** The trial page: whether it is offered, the servers with their own allowance, and what is left. */
    public function trial(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        if (($closed = TrialScreenCustomer::closedReason($tenant)) !== null) {
            return response()->json(['ok' => true, 'offered' => false, 'reason' => $closed]);
        }
        if (! BuyGate::admitted($tenant, $user)) {
            return response()->json(['ok' => true, 'offered' => false, 'reason' => BuyGate::REFUSAL, 'code' => 'invite_only']);
        }

        $screen = app(TrialScreenCustomer::class);
        $source = $this->source($tenant);
        $state = $screen->menuState($tenant, $user);
        if ($state['panels']->isEmpty()) {
            return response()->json(['ok' => true, 'offered' => false, 'reason' => 'در حال حاضر سروری برای تست باز نیست.']);
        }

        $settings = TrialPolicy::settings($source);
        $servers = $state['panels']->map(function ($panel) use ($source, $state) {
            $own = TrialPolicy::forPanel($source, $panel);
            $pool = TrialPolicy::locationsFor($source, $panel);
            $choose = TrialPolicy::effectiveLocationMode($source, $panel) === TrialPolicy::LOC_CHOOSE && $pool->count() > 1;

            return [
                'id' => $panel->id,
                'name' => PremiumEmoji::strip((string) $panel->name),
                'gb' => $own['gb'],
                'days' => $own['days'],
                'hours' => $own['hours'],
                // «تست‌شده»: the server this customer may not test again (per-server rule only).
                'done' => in_array((int) $panel->id, $state['tested'], true),
                // Set when the customer picks the location (انتخاب مشتری); trialClaim then needs `location`.
                'locations' => $choose ? $pool->map(fn ($l) => ['id' => $l->id, 'name' => PremiumEmoji::strip((string) $l->name)])->values()->all() : [],
            ];
        })->values()->all();

        return response()->json([
            'ok' => true,
            'offered' => true,
            'gb' => $settings['gb'],
            'days' => $settings['days'],
            'hours' => $settings['hours'],
            'servers' => $servers,
            // «بدون محدودیت (معاف)»: an exempt admin or reseller skips the caps.
            'exempt' => $state['exempt'],
            // Tests left under a numeric cap; null under «از هر سرور یک تست».
            'remaining' => $state['remaining'],
            // «تست باقی‌مانده: ۲ از ۳»: the allowance the remaining count is out of (null when per server).
            'max' => $settings['max'] === TrialPolicy::UNLIMITED ? null : (int) $settings['max'],
            'perServer' => ! $state['exempt'] && $settings['max'] === TrialPolicy::UNLIMITED,
            'extra' => $state['repeats'],
            'windowDays' => $settings['window'],
            // The whole allowance is spent: the sentence the bot would alert with, or null.
            'refusal' => $state['refusal'],
        ]);
    }

    /** Claim one test on a server. The allowance, the lock and the order are TrialScreenCustomer::claimFor's. */
    public function trialClaim(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        if (($closed = TrialScreenCustomer::closedReason($tenant)) !== null) {
            return response()->json(['error' => $closed], 403);
        }
        $panelId = self::id($request, 'server');
        $locationId = self::text($request, 'location') === '' ? null : self::id($request, 'location');
        if ($panelId === null || (self::text($request, 'location') !== '' && $locationId === null)) {
            return response()->json(['error' => 'سرور نامعتبر است.'], 422);
        }
        if ($refusal = $this->inviteRefusal($tenant, $user) ?? $this->gateRefusal($tenant, $user, false, 'trial')) {
            return $refusal;
        }

        // On top of claimFor's family-wide lock: a repeated tap is turned away here, before it has
        // read anything, with the same sentence the bot uses for it.
        $lock = Cache::lock('miniapp:trial:'.$user->id, 15);
        if (! $lock->get()) {
            return response()->json(['error' => 'درخواست قبلی شما در حال بررسی است؛ چند لحظه دیگر دوباره تلاش کنید.', 'code' => 'busy'], 429);
        }

        try {
            $result = app(TrialScreenCustomer::class)->claimFor($tenant, $user, $panelId, $locationId);
        } finally {
            $lock->release();
        }

        $locations = fn () => isset($result['pool'])
            ? $result['pool']->map(fn ($l) => ['id' => $l->id, 'name' => PremiumEmoji::strip((string) $l->name)])->values()->all()
            : [];

        switch ($result['status']) {
            case 'ok':
                break;
            case 'busy':
                return response()->json(['error' => $result['message'], 'code' => 'busy'], 429);
            case 'pick_location':
                return response()->json(['error' => 'لوکیشنی که می‌خواهید تست کنید را انتخاب کنید.', 'code' => 'pick_location', 'locations' => $locations()], 422);
            case 'location_gone':
                return response()->json(['error' => $result['message'], 'code' => 'location_gone', 'locations' => $locations()], 409);
            case 'unavailable':
                return response()->json(['error' => $result['message'], 'code' => 'gone'], 422);
            case 'no_location':
                return response()->json(['error' => $result['message'], 'code' => 'no_location'], 422);
            case 'refused':
            case 'denied':
                return response()->json(['error' => $result['message'], 'code' => 'used'], 422);
            default:
                return response()->json(['error' => 'خطا در ساخت تست.'], 500);
        }

        $order = $result['order']->fresh();
        $account = Account::where('order_id', $order->id)->where('bot_user_id', $user->id)->first();

        return response()->json([
            'ok' => true,
            // The account exists once the provisioning job has run (inline on a sync queue); until
            // then the config arrives in the bot chat, as it does for a bot claim.
            'state' => $account ? 'ready' : 'preparing',
            'accountId' => $account?->id,
            'orderId' => $order->id,
            'server' => ['id' => $result['panel']->id, 'name' => PremiumEmoji::strip((string) $result['panel']->name)],
            'gb' => $result['settings']['gb'],
            'days' => $result['settings']['days'],
            'hours' => $result['settings']['hours'],
        ]);
    }

    // ── join gift (row 14) ──────────────────────────────────────────────

    // ── lucky wheel (row 10) ────────────────────────────────────────────

    /** The wheel's page: on or off, the cooldown, when the next turn is and the last result. No prizes, no odds. */
    public function lottery(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        $state = app(LotteryScreen::class)->status($tenant, $user);
        if (! $state['enabled']) {
            return response()->json(['ok' => true, 'offered' => false, 'reason' => 'گردونه شانس غیرفعال است.']);
        }

        $next = $state['next'];
        $waiting = $next?->isFuture() === true;
        // While the turn is not back, the last result stays on the page — the bot's own rule.
        $last = $user->meta['last_spin_prize'] ?? null;

        return response()->json([
            'ok' => true,
            'offered' => true,
            // Only whether anything CAN be won, never what or how likely (the bot hides both).
            'winnable' => $state['winnable'],
            'cooldownHours' => $state['hours'],
            'canSpin' => ! $waiting,
            'next' => $waiting ? self::when($next) : null,
            'last' => $waiting && is_array($last)
                ? ['blank' => FairLottery::isBlank($last), 'label' => FairLottery::isBlank($last) ? 'پوچ' : FairLottery::label($last)]
                : null,
        ]);
    }

    /** One spin. LotteryScreen::spinFor holds the cooldown under the family row locks and draws the prize. */
    public function lotterySpin(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        $screen = app(LotteryScreen::class);
        if (! $screen->status($tenant, $user)['enabled']) {
            return response()->json(['error' => 'گردونه شانس غیرفعال است.'], 403);
        }
        // An invite-only shop's door, then the rules and channels: a spin can hand out a free
        // service or wallet cash, the things they stand in front of for a trial.
        if ($refusal = $this->inviteRefusal($tenant, $user) ?? $this->gateRefusal($tenant, $user, false, null)) {
            return $refusal;
        }

        $lock = Cache::lock('miniapp:lottery:'.$user->id, 15);
        if (! $lock->get()) {
            return $this->busy();
        }

        try {
            $result = $screen->spinFor($tenant, $user);
        } finally {
            $lock->release();
        }

        if ($result['unavailable'] ?? false) {
            // Rolled back before anything was written: the spin is still theirs.
            return response()->json(['error' => 'جایزه‌ای که افتاد همین الان در دسترس نیست؛ نوبت شما مصرف نشد، دوباره بچرخانید.', 'code' => 'prize_unavailable'], 409);
        }
        if (! $result['allowed']) {
            $next = $result['next_at'];
            // The shop's switch turned off between the check above and the spin's own re-read.
            if ($next === null || ! $next->isFuture()) {
                return response()->json(['error' => 'گردونه شانس غیرفعال است.'], 403);
            }

            return response()->json([
                'error' => 'قبلاً چرخانده‌اید. نوبت بعدی '.$next->diffForHumans(),
                'code' => 'cooldown',
                'next' => self::when($next),
            ], 422);
        }

        $prize = $result['prize'];
        $code = $result['code'];
        $kind = match (true) {
            $code !== null => 'code',
            $prize['kind'] === FairLottery::CONFIG => 'service',
            FairLottery::isBlank($prize) => 'nothing',
            default => 'wallet',
        };

        $state = $screen->status($tenant, $user);

        return response()->json([
            'ok' => true,
            'result' => [
                'kind' => $kind,
                'label' => $kind === 'nothing' ? null : FairLottery::label($prize),
                'amount' => $kind === 'wallet' ? (int) ($prize['amount'] ?? 0) : null,
                'code' => $code?->code,
                'expiresAt' => $code?->expires_at?->toIso8601String(),
                'expiresLabel' => $code ? Jalali::date($code->expires_at) : null,
                'orderId' => $result['order']?->id,
            ],
            'message' => trim(strip_tags(html_entity_decode(LotteryScreen::outcomeText($tenant, $prize, $code)))),
            'wallet' => (int) ($user->fresh()->wallet_balance ?? 0),
            'next' => self::when($state['next']),
        ]);
    }

    // ── raffles (row 11) ────────────────────────────────────────────────

    /** The raffles open for entries, with the customer's own entry. Channel membership is checked on join, not here. */
    public function raffles(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        $page = self::pageNumber($request);
        $query = Raffle::where('tenant_id', $tenant->id)->where('status', Raffle::OPEN)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()));
        $total = (clone $query)->count();
        $rows = $query->orderByRaw('ends_at is null')->orderBy('ends_at')->orderBy('id')
            ->offset($page * self::PER_PAGE)->limit(self::PER_PAGE)->get();

        $joined = RaffleEntry::where('bot_user_id', $user->id)->whereIn('raffle_id', $rows->pluck('id'))
            ->pluck('raffle_id')->all();
        $service = app(RaffleService::class);

        return response()->json([
            'ok' => true,
            'raffles' => $rows->map(function (Raffle $raffle) use ($joined, $service, $user) {
                // Without the bot: the channel condition needs a Telegram call per raffle, so it is
                // asked on raffleJoin only. Every other condition is answered here.
                $why = in_array($raffle->id, $joined, true) ? null : $service->refusal($raffle, $user);

                return [
                    'id' => $raffle->id,
                    'title' => PremiumEmoji::strip((string) $raffle->title),
                    'prizes' => array_map(fn (array $p) => [
                        'rank' => (int) $p['rank'],
                        'rankLabel' => RafflePrize::rankLabel((int) $p['rank']),
                        'label' => RafflePrize::publicLabel($p),
                    ], $raffle->rankedPrizes()),
                    'entries' => $raffle->entries()->count(),
                    'endsAt' => $raffle->ends_at?->toIso8601String(),
                    'endsLabel' => $raffle->ends_at ? Jalali::dateTime($raffle->ends_at) : null,
                    'joined' => in_array($raffle->id, $joined, true),
                    'canJoin' => $why === null,
                    'refusal' => $why,
                    'needsChannels' => in_array('channels', $raffle->conditionKeys(), true),
                ];
            })->values()->all(),
            'more' => ($page + 1) * self::PER_PAGE < $total,
            'total' => $total,
        ]);
    }

    /** Enter a raffle. RaffleService::refusal states who may; join is the unique-keyed, idempotent insert. */
    public function raffleJoin(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        $id = self::id($request, 'raffle');
        $raffle = $id === null ? null : Raffle::where('tenant_id', $tenant->id)->find($id);
        if (! $raffle) {
            return response()->json(['error' => 'این قرعه‌کشی دیگر وجود ندارد.', 'code' => 'gone'], 404);
        }
        $raffle = RaffleScreen::currentRound($tenant, $raffle);

        // A raffle hands out prizes — a free service among them — so the shop's rules and forced-join
        // channels come first, as they do for a trial or the membership gift.
        if ($gate = $this->gate($tenant, $user)) {
            return response()->json([
                'error' => 'برای شرکت در قرعه‌کشی، اول شرایط فروشگاه را انجام دهید.',
                'code' => 'gate',
                'gate' => $gate,
            ], 403);
        }

        // With the real bot: the channels condition is a getChatMember call, and without one the
        // rule would pass for everybody.
        if (($why = app(RaffleService::class)->refusal($raffle, $user, TelegramSender::bot($tenant))) !== null) {
            return response()->json(['error' => $why, 'code' => 'refused'], 422);
        }

        $lock = Cache::lock('miniapp:raffle:'.$user->id.':'.$raffle->id, 10);
        if (! $lock->get()) {
            return $this->busy();
        }

        try {
            $new = app(RaffleService::class)->join($raffle, $user);
        } finally {
            $lock->release();
        }

        return response()->json([
            'ok' => true,
            'raffle' => $raffle->id,
            'title' => PremiumEmoji::strip((string) $raffle->title),
            'already' => ! $new,
            'entries' => $raffle->entries()->count(),
            'endsAt' => $raffle->ends_at?->toIso8601String(),
            'endsLabel' => $raffle->ends_at ? Jalali::dateTime($raffle->ends_at) : null,
        ]);
    }

    // ── plan waitlist (row 25) ──────────────────────────────────────────

    /** The invite page: link, count, the reward the shop really pays, the leaderboard and the invitee's own welcome code. */
    public function referralClub(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;
        if (! MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant), 'invite')) {
            return response()->json(['error' => 'دعوت دوستان در این فروشگاه غیرفعال است.'], 403);
        }

        $handle = ltrim(trim((string) $tenant->bot_username), '@');
        $link = $handle !== '' ? "https://t.me/{$handle}?start={$user->telegram_id}" : null;

        return response()->json([
            'ok' => true,
            'link' => $link,
            'count' => BotUser::where('tenant_id', $tenant->id)->where('referrer_id', $user->id)->count(),
            'reward' => ReferralRewardScreen::rewardForCustomer($tenant),
            // The advertisement the customer forwards, as plain text (the bot sends it as HTML).
            'shareText' => $link ? trim(html_entity_decode(strip_tags(InviteScreen::shareCard($tenant, $handle, null)))) : null,
            'welcomeCode' => $this->welcomeCode($tenant, $user),
        ]);
    }

    /** The code this customer was given for arriving through an invite and has not spent, or null. */
    private function welcomeCode(Tenant $tenant, BotUser $user): ?array
    {
        $code = ReferralGift::pocket($user);
        $row = $code !== null ? ReferralGift::codeOf($tenant, $code) : null;
        if ($row === null || ($row->expires_at !== null && $row->expires_at->isPast())) {
            return null;
        }

        return [
            'code' => $row->code,
            'expiresAt' => $row->expires_at?->toIso8601String(),
            'expiresLabel' => Jalali::date($row->expires_at),
        ];
    }
}
