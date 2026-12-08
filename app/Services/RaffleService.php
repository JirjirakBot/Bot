<?php

namespace App\Services;

use App\Bot\Kernel\Guards;
use App\Bot\Screens\RaffleAdminScreen;
use App\Exceptions\RaffleDrawRefused;
use App\Jobs\BroadcastMessageJob;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Raffle;
use App\Models\RaffleEntry;
use App\Models\RaffleWinner;
use App\Support\AdminNotifier;
use App\Support\BuyGate;
use App\Support\CopyButton;
use App\Support\Jalali;
use App\Support\NoticeAction;
use App\Support\Num;
use App\Support\OfferCode;
use App\Support\PlanStock;
use App\Support\RafflePrize;
use App\Support\Segment;
use App\Support\TelegramSender;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Everything a raffle does that is not a screen: who may join, the draw, and handing over prizes.
 *
 * Here and not in the admin screen, because the draw has two callers — «🎲 قرعه‌کشی» on the card and
 * `bot:raffles-due` when an end time passes — and they must be the same draw, not two that agree today.
 *
 * ── The draw is fair and happens once ───────────────────────────────────────────────────────
 *
 * Winners are picked with `random_int` (the OS CSPRNG) by a Fisher–Yates shuffle of the eligible
 * entries, under a row lock on the raffle that also flips it to «drawn»: two admins tapping at once,
 * or an admin tapping as the scheduler fires, draw exactly once. Admins and banned users are not
 * drawn; nobody wins two ranks.
 *
 * ── A prize is handed over once, and re-sending is not re-giving ────────────────────────────
 *
 * `raffle_winners.delivery` records what was given — the minted code, the credited amount, the order
 * that builds the service — BEFORE the winner is told. So when the message does not arrive (they
 * blocked the bot) the prize is not lost, and «🔄 ارسال دوباره» sends the same code again rather than
 * minting a second one.
 */
final class RaffleService
{
    /** Who may join, by rule key. An empty list is everyone. */
    public const RULES = [
        'buyers' => '🛒 فقط کسانی که خرید کرده‌اند',
        'active' => '✅ فقط دارندگان سرویس فعال',
        'channels' => '📢 عضو کانال‌های اجباری',
    ];

    public function __construct(
        private readonly Guards $guards,
        private readonly WalletService $wallet,
    ) {}

    // ── joining ─────────────────────────────────────────────────────────

    /**
     * Why this person may not join, or null when they may.
     *
     * `$bot` is the one the tap arrived on, for the channel check: membership is asked of Telegram,
     * as the buy screen asks it.
     */
    public function refusal(Raffle $raffle, BotUser $user, ?Nutgram $bot = null): ?string
    {
        if (! $raffle->acceptsEntries()) {
            return 'ثبت‌نام این قرعه‌کشی بسته شده است.';
        }
        if ($user->is_banned) {
            return 'امکان شرکت در قرعه‌کشی برای شما وجود ندارد.';
        }
        if ($this->guards->isAdmin($raffle->tenant, (int) $user->telegram_id)) {
            return 'ادمین‌های فروشگاه در قرعه‌کشی شرکت داده نمی‌شوند.';
        }

        foreach ($raffle->conditionKeys() as $rule) {
            $reason = match ($rule) {
                'buyers' => Order::where('bot_user_id', $user->id)->sales()->exists()
                    ? null : 'این قرعه‌کشی مخصوص مشتریانی است که دست‌کم یک خرید داشته‌اند.',
                'active' => $this->hasActiveService($user)
                    ? null : 'این قرعه‌کشی مخصوص کسانی است که الان سرویس فعال دارند.',
                'channels' => ($bot && ($missing = BuyGate::missingChannels($bot, $raffle->tenant)) !== [])
                    ? 'برای شرکت، ابتدا در کانال‌های فروشگاه عضو شوید: '.implode('، ', $missing)
                    : null,
                default => null,
            };
            if ($reason !== null) {
                return $reason;
            }
        }

        return null;
    }

    /** Enter them. True when this is a new entry, false when they were already in. */
    public function join(Raffle $raffle, BotUser $user): bool
    {
        // The unique key makes «one entry each» true under a double tap, not merely checked.
        return RaffleEntry::firstOrCreate(['raffle_id' => $raffle->id, 'bot_user_id' => $user->id])->wasRecentlyCreated;
    }

    private function hasActiveService(BotUser $user): bool
    {
        return Account::where('bot_user_id', $user->id)
            ->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->exists();
    }

    /**
     * Why this raffle cannot take entries yet, or null: every prize complete, an end time still ahead,
     * and no other raffle already open (two would make every announcement's button ambiguous).
     */
    public function openRefusal(Raffle $raffle): ?string
    {
        foreach ($raffle->rankedPrizes() as $prize) {
            if (! RafflePrize::isComplete($prize)) {
                return 'جایزهٔ '.RafflePrize::rankLabel((int) $prize['rank']).' تعیین نشده؛ اول همهٔ جایزه‌ها را کامل کنید.';
            }
        }
        if ($raffle->ends_at !== null && $raffle->ends_at->isPast()) {
            return 'زمان پایان گذشته است؛ اول «⏰ زمان پایان» را عوض کنید.';
        }
        $other = Raffle::withoutGlobalScopes()->where('tenant_id', $raffle->tenant_id)->where('status', Raffle::OPEN)->whereKeyNot($raffle->id)->first();
        if ($other) {
            return 'قرعه‌کشی «'.$other->title.'» الان در حال ثبت‌نام است؛ هم‌زمان فقط یک قرعه‌کشی باز می‌ماند. اول آن را ببندید.';
        }

        return null;
    }

    // ── the draw ────────────────────────────────────────────────────────

    /** Why this raffle cannot be drawn yet, or null when it can. */
    public function drawRefusal(Raffle $raffle): ?string
    {
        if ($raffle->status === Raffle::DRAWN) {
            return 'این قرعه‌کشی قبلاً انجام شده است.';
        }
        if ($raffle->status === Raffle::DRAFT) {
            return 'این قرعه‌کشی هنوز شروع نشده؛ اول ثبت‌نام را باز کنید.';
        }
        $prizes = $raffle->rankedPrizes();
        if ($prizes === []) {
            return 'هنوز جایزه‌ای تعریف نشده است.';
        }
        foreach ($prizes as $prize) {
            if (! RafflePrize::isComplete($prize)) {
                return 'جایزهٔ '.RafflePrize::rankLabel((int) $prize['rank']).' کامل نیست (مثلاً پلنش حذف شده). اول آن را درست کنید.';
            }
            // A product whose stock is gone would be drawn, «won», and then fail in the provisioning
            // queue — a winner announced to everyone, holding nothing. Refused before anybody wins.
            if (($prize['kind'] ?? null) === RafflePrize::PLAN && ($plan = RafflePrize::plan($prize)) && PlanStock::soldOut($plan)) {
                return 'موجودی «'.$plan->name.'» (جایزهٔ '.RafflePrize::rankLabel((int) $prize['rank']).') تمام شده؛ اول موجودی را شارژ کنید.';
            }
            // The same for a plan the seller switched off between two nightly rounds: drawn, it would be
            // built anyway — on a plan the shop has stopped offering.
            if (($prize['kind'] ?? null) === RafflePrize::PLAN && ($plan = RafflePrize::plan($prize)) && ! $plan->is_active) {
                return '«'.$plan->name.'» (جایزهٔ '.RafflePrize::rankLabel((int) $prize['rank']).') الان فروخته نمی‌شود (غیرفعال است)؛ اول آن را فعال کنید یا جایزه را عوض کنید.';
            }
        }

        return null;
    }

    /**
     * Draw, hand over the prizes, tell everyone. Returns the raffle as drawn.
     *
     * @throws RaffleDrawRefused when it cannot be drawn — drawRefusal() says why
     */
    public function draw(Raffle $raffle, ?int $by = null): Raffle
    {
        [$drawn, $next] = DB::transaction(function () use ($raffle, $by): array {
            $locked = Raffle::withoutGlobalScopes()->whereKey($raffle->id)->lockForUpdate()->firstOrFail();

            if (($why = $this->drawRefusal($locked)) !== null) {
                throw new RaffleDrawRefused($why);
            }

            $prizes = $locked->rankedPrizes();
            $picked = self::pick($this->eligibleUserIds($locked), count($prizes));

            foreach ($picked as $i => $userId) {
                RaffleWinner::create([
                    'raffle_id' => $locked->id,
                    'bot_user_id' => $userId,
                    'rank' => (int) $prizes[$i]['rank'],
                    'status' => RaffleWinner::PENDING,
                ]);
            }

            $locked->update(['status' => Raffle::DRAWN, 'drawn_at' => now(), 'drawn_by' => $by]);
            AuditLog::record($locked->tenant_id, 'raffle.drawn', $by, $locked, [
                'entries' => $locked->entries()->count(),
                'winners' => $picked,
            ]);

            // Under the same lock that marked this round drawn: the draw happens once, so the next
            // round is opened once — whether the scheduler or an admin's tap got here first.
            return [$locked, $this->openNextRound($locked)];
        });

        // Outside the lock: handing over a prize talks to Telegram and queues provisioning, and none
        // of that may hold the raffle row. A failure here is recorded on the winner, not rolled back.
        foreach ($drawn->currentWinners()->with('botUser')->get() as $winner) {
            $this->deliver($winner);
        }
        $this->announceResults($drawn);
        if ($next !== null && $next->status === Raffle::OPEN) {
            $this->announceRound($next);
        }

        // A notice that cannot be posted must not turn a finished draw into an error.
        try {
            $this->reportDraw($drawn, $by, $next);
        } catch (Throwable $e) {
            report($e);
        }

        return $drawn->fresh();
    }

    /**
     * «قرعه‌کشی شبانه»: the next round of a repeating raffle, with the same title, prizes and rules,
     * drawn at the schedule's next occurrence — or null when this raffle does not repeat, or has
     * already opened its next round.
     *
     * Opened straight away, unless another raffle is taking entries: only one may, so the round is
     * then kept as a draft for the admin to open (and the draw report says so).
     */
    private function openNextRound(Raffle $drawn): ?Raffle
    {
        if (! $drawn->repeats() || $drawn->next_round_id !== null) {
            return null;
        }
        $endsAt = $drawn->nextOccurrence(now());
        if ($endsAt === null) {
            return null;
        }

        $busy = Raffle::withoutGlobalScopes()->where('tenant_id', $drawn->tenant_id)
            ->where('status', Raffle::OPEN)->whereKeyNot($drawn->id)->exists();

        $next = Raffle::withoutGlobalScopes()->create([
            'tenant_id' => $drawn->tenant_id,
            'title' => $drawn->title,
            'description' => $drawn->description,
            'status' => $busy ? Raffle::DRAFT : Raffle::OPEN,
            'repeat' => $drawn->repeat,
            'repeat_minute' => $drawn->repeat_minute,
            'repeat_weekday' => $drawn->repeat_weekday,
            'series_id' => $drawn->series_id ?? $drawn->id,
            'round' => ((int) $drawn->round ?: 1) + 1,
            'prizes' => $drawn->prizes,
            'conditions' => $drawn->conditions,
            'ends_at' => $endsAt,
            'opened_at' => $busy ? null : now(),
            'created_by' => $drawn->created_by,
        ]);
        $drawn->update(['next_round_id' => $next->id, 'series_id' => $drawn->series_id ?? $drawn->id]);
        AuditLog::record($drawn->tenant_id, 'raffle.next_round', null, $next, ['from' => $drawn->id, 'round' => $next->round]);

        return $next;
    }

    /**
     * Tell the shop's customers the new round is open — the announcement an admin's «📣 اعلام به
     * کاربران» sends, through the same broadcast pipeline, audience and join button, so a nightly
     * round reads exactly like a raffle the admin announced by hand.
     */
    private function announceRound(Raffle $round): void
    {
        BroadcastMessageJob::dispatch(
            $round->tenant_id, [], RaffleAdminScreen::announcement($round), null,
            segment: in_array('active', $round->conditionKeys(), true) ? 'active' : 'all',
            button: ['kind' => 'raffle', 'id' => $round->id, 'label' => '🎟 شرکت در قرعه‌کشی'],
        );
        AuditLog::record($round->tenant_id, 'raffle.announced', null, $round, ['automatic' => true]);
    }

    /**
     * «🎲 قرعه‌کشی … انجام شد» with the winners, to the shop's «📊 گزارش‌ها» stream.
     *
     * Manual and automatic draws alike: the scheduler's draw used to DM each admin by itself and a
     * tapped one said nothing beyond the alert on the tapper's own screen, so a shop with a reports
     * channel had no record of either. Through AdminNotifier, so a shop without a channel still gets
     * the DMs it always did.
     */
    public function reportDraw(Raffle $raffle, ?int $by = null, ?Raffle $next = null): void
    {
        $lines = ['🎲 قرعه‌کشی «'.$raffle->title.'» '.($by === null ? 'خودکار انجام شد' : 'انجام شد'), '━━━━━━━━━━━━━━'];
        if ($by !== null) {
            $admin = BotUser::where('tenant_id', $raffle->tenant_id)->where('telegram_id', $by)->first();
            $lines[] = '👤 توسط: '.(trim((string) ($admin?->first_name ?? '')) ?: (string) $by);
        }
        $lines[] = '👥 شرکت‌کننده: '.$raffle->entries()->count().' نفر';
        $lines[] = '';

        $winners = $raffle->currentWinners()->with('botUser')->get();
        foreach ($winners as $winner) {
            $lines[] = RafflePrize::rankLabel((int) $winner->rank).': '.trim((string) ($winner->botUser?->first_name ?? '—'))
                .($winner->botUser?->username ? ' @'.$winner->botUser->username : '')
                .' — '.RafflePrize::label($this->prizeFor($raffle, (int) $winner->rank) ?? []);
        }
        if ($winners->isEmpty()) {
            $lines[] = 'کسی برای قرعه‌کشی نبود.';
        }
        if ($next !== null) {
            $lines[] = '';
            $lines[] = $next->status === Raffle::OPEN
                ? '🔁 دور '.Num::persian((string) $next->round).' باز شد و به کاربران اعلام شد — قرعه: '.Jalali::dateTime($next->ends_at)
                : '🔁 دور '.Num::persian((string) $next->round).' ساخته شد، اما چون قرعه‌کشی دیگری در حال ثبت‌نام است، پیش‌نویس ماند؛ از کارتش باز کنید.';
        }

        $kb = InlineKeyboardMarkup::make()->addRow(NoticeAction::button('🎲 مشاهدهٔ قرعه‌کشی', "araf:{$raffle->id}"));
        if ($next !== null) {
            $kb->addRow(NoticeAction::button('🔁 دور بعد', "araf:{$next->id}"));
        }

        AdminNotifier::send($raffle->tenant, implode("\n", $lines), $kb, 'reports', scope: 'marketing');
    }

    /**
     * The users who may be drawn: entered, not banned, not an admin, and not already a winner of this
     * raffle (a replaced one included — they have had their turn).
     *
     * @return list<int>
     */
    private function eligibleUserIds(Raffle $raffle): array
    {
        $taken = RaffleWinner::where('raffle_id', $raffle->id)->pluck('bot_user_id')->all();

        return BotUser::whereIn('id', RaffleEntry::where('raffle_id', $raffle->id)->select('bot_user_id'))
            ->where('is_banned', false)
            ->whereNotIn('id', $taken ?: [0])
            ->get(['id', 'telegram_id'])
            ->reject(fn (BotUser $u) => $this->guards->isAdmin($raffle->tenant, (int) $u->telegram_id))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * `$count` distinct ids, uniformly at random — a partial Fisher–Yates over the OS CSPRNG.
     *
     * Public and static so the fairness of the pick is testable on its own.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public static function pick(array $ids, int $count): array
    {
        $ids = array_values($ids);
        $n = count($ids);
        $count = min($count, $n);

        for ($i = 0; $i < $count; $i++) {
            $j = random_int($i, $n - 1);
            [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
        }

        return array_slice($ids, 0, $count);
    }

    // ── prizes ──────────────────────────────────────────────────────────

    /** Hand over the prize (once) and tell the winner. */
    public function deliver(RaffleWinner $winner): RaffleWinner
    {
        $raffle = $winner->raffle;
        $prize = $this->prizeFor($raffle, (int) $winner->rank);

        try {
            // Under a lock on the winner's row, and the record written in the same transaction as the
            // prize: two taps on «🔄 ارسال دوباره» at once would otherwise both find nothing given and
            // credit the wallet twice. The second waits, reads `given_at`, and gives nothing.
            DB::transaction(function () use ($winner, $raffle, $prize): void {
                $locked = RaffleWinner::whereKey($winner->id)->lockForUpdate()->firstOrFail();
                $delivery = (array) ($locked->delivery ?? []);
                if (isset($delivery['given_at'])) {
                    return;
                }

                $delivery = array_merge($delivery, $this->give($raffle, $locked, $prize));
                $delivery['given_at'] = now()->toDateTimeString();
                unset($delivery['error']);
                $locked->update(['delivery' => $delivery]);
            });
        } catch (Throwable $e) {
            report($e);
            $winner->update([
                'status' => RaffleWinner::FAILED,
                'delivery' => array_merge((array) ($winner->fresh()?->delivery ?? []), ['error' => mb_substr($e->getMessage(), 0, 300)]),
            ]);

            return $winner->fresh() ?? $winner;
        }

        return $this->notify($winner->fresh() ?? $winner);
    }

    /** @return array<string, mixed> what was given */
    private function give(Raffle $raffle, RaffleWinner $winner, ?array $prize): array
    {
        if ($prize === null || ! RafflePrize::isComplete($prize)) {
            throw new RuntimeException('Raffle #'.$raffle->id.' has no usable prize for rank '.$winner->rank.'.');
        }

        $user = $winner->botUser;
        $days = max(1, (int) ($prize['days'] ?? RafflePrize::DEFAULT_DAYS));

        return match ($prize['kind']) {
            RafflePrize::PERCENT, RafflePrize::FIXED => (function () use ($raffle, $prize, $days, $user): array {
                // The winner's own: a prize code is drawn for a person, and one that any account
                // could spend is a prize that can be handed to — or collected by — somebody else.
                $code = $prize['kind'] === RafflePrize::PERCENT
                    ? OfferCode::issuePercent($raffle->tenant, 'RAF', (int) $prize['value'], $days, for: $user)
                    : OfferCode::issueFixed($raffle->tenant, 'RAF', (int) $prize['value'], $days, for: $user);

                return ['code_id' => $code->id, 'code' => $code->code, 'expires_at' => $code->expires_at?->toDateTimeString()];
            })(),
            RafflePrize::WALLET => (function () use ($user, $prize, $raffle): array {
                $this->wallet->credit($user, (int) $prize['value'], 'adjustment', 'Raffle prize: '.$raffle->title, $raffle);

                return ['amount' => (int) $prize['value']];
            })(),
            RafflePrize::PLAN => (function () use ($raffle, $winner, $prize, $user): array {
                // A zero-toman PAID order: the shape the system uses for everything it delivers without
                // taking money. The provisioning job builds it — or takes it from a product's stock —
                // delivers it, and owns the retry and the admin alert if the panel refuses.
                $order = Order::create([
                    'tenant_id' => $raffle->tenant_id,
                    'bot_user_id' => $user->id,
                    'plan_id' => (int) $prize['plan_id'],
                    'type' => 'new',
                    'status' => 'paid',
                    'amount' => 0,
                    'currency' => $raffle->tenant->currency ?? 'IRT',
                    'meta' => ['raffle_id' => $raffle->id, 'raffle_rank' => (int) $winner->rank],
                ]);
                // After commit: the job must find the order, and a rolled-back prize must build nothing.
                ProvisionAccountJob::dispatch($order->id)->afterCommit();

                return ['order_id' => $order->id, 'tracking' => $order->tracking_number];
            })(),
            RafflePrize::TEXT => ['text' => (string) $prize['text']],
        };
    }

    /** Tell the winner what they won — the same message on a re-send. */
    public function notify(RaffleWinner $winner): RaffleWinner
    {
        if ($winner->status === RaffleWinner::FAILED && ! isset(($winner->delivery ?? [])['given_at'])) {
            return $winner;
        }

        $raffle = $winner->raffle;
        $prize = $this->prizeFor($raffle, (int) $winner->rank) ?? [];
        $delivery = (array) ($winner->delivery ?? []);
        $kb = InlineKeyboardMarkup::make();

        $text = '🎉 <b>تبریک!</b> در قرعه‌کشی «'.e($raffle->title).'» '.RafflePrize::rankLabel((int) $winner->rank)." شدید.\n\n"
            .'🎁 جایزهٔ شما: '.e(RafflePrize::label($prize))."\n";

        $text .= match ($prize['kind'] ?? null) {
            RafflePrize::PERCENT, RafflePrize::FIXED => "\n🎟 کد شما: <code>".e((string) ($delivery['code'] ?? ''))."</code>\n"
                .(! empty($delivery['expires_at']) ? '⏳ تا '.Jalali::date($delivery['expires_at']).' معتبر است — ' : '')
                .'هنگام خرید، «کد تخفیف دارم» را بزنید.',
            RafflePrize::WALLET => "\n👛 به کیف پولتان اضافه شد.",
            RafflePrize::PLAN => "\n📦 سرویس شما در حال آماده شدن است و به‌محض ساخته شدن، همین‌جا تحویل داده می‌شود.",
            RafflePrize::TEXT => "\n".e((string) ($delivery['text'] ?? '')),
            default => '',
        };

        if (! empty($delivery['code'])) {
            CopyButton::addTo($kb, CopyButton::code((string) $delivery['code']));
        }
        // Beside the message, not over it: a prize message carries a code, and a menu drawn on top of
        // it would erase the code the moment it is tapped — see NoticeAction.
        $kb->addRow(NoticeAction::button('🏠 منوی اصلی', 'menu:main'));

        $outcome = TelegramSender::toTenantChat($raffle->tenant, (int) $winner->botUser->telegram_id, fn (Nutgram $bot) => $bot->sendMessage(
            text: $text,
            chat_id: (int) $winner->botUser->telegram_id,
            parse_mode: 'HTML',
            reply_markup: $kb,
        ));

        $winner->update(['status' => $outcome === 'sent' ? RaffleWinner::DELIVERED : RaffleWinner::UNNOTIFIED]);

        return $winner;
    }

    /**
     * A new winner for this rank, drawn from the entries nobody has won with yet.
     *
     * For a prize that could not be handed over, or a winner who never got the message. What the
     * previous winner was already GIVEN stays given — except an unseen discount code, which nobody
     * but the bot knows and is switched off so it cannot surface later.
     */
    public function replace(RaffleWinner $winner, ?int $by = null): ?RaffleWinner
    {
        $new = DB::transaction(function () use ($winner, $by): ?RaffleWinner {
            $raffle = Raffle::withoutGlobalScopes()->whereKey($winner->raffle_id)->lockForUpdate()->firstOrFail();
            // A winner who HAS their prize is not replaced — the button is not drawn for one, and a stale
            // callback from before the resend must not take the rank off somebody who now holds it.
            $current = RaffleWinner::whereKey($winner->id)->whereNull('replaced_at')
                ->where('status', '!=', RaffleWinner::DELIVERED)->first();
            if (! $current) {
                return null;
            }

            $picked = self::pick($this->eligibleUserIds($raffle), 1);
            if ($picked === []) {
                return null;
            }

            $current->update(['replaced_at' => now()]);
            if (! empty(($current->delivery ?? [])['code_id']) && $current->status !== RaffleWinner::DELIVERED) {
                DiscountCode::whereKey((int) $current->delivery['code_id'])->update(['is_active' => false]);
            }

            $next = RaffleWinner::create([
                'raffle_id' => $raffle->id,
                'bot_user_id' => $picked[0],
                'rank' => $current->rank,
                'status' => RaffleWinner::PENDING,
            ]);
            AuditLog::record($raffle->tenant_id, 'raffle.winner_replaced', $by, $raffle, [
                'rank' => $current->rank, 'from' => $current->bot_user_id, 'to' => $picked[0],
            ]);

            return $next;
        });

        return $new ? $this->deliver($new->load('botUser')) : null;
    }

    /** «قرعه‌کشی انجام شد» to everyone who entered and did not win, with the winners half-hidden. */
    public function announceResults(Raffle $raffle): void
    {
        $winners = $raffle->currentWinners()->with('botUser')->get();
        $segment = 'raffle:'.$raffle->id;

        // Counted here only to skip an empty broadcast; the recipients themselves are paged by the
        // broadcast job from the segment, never plucked into one array and carried in its payload.
        if (! Segment::users($raffle->tenant, $segment)->exists()) {
            return;
        }

        BroadcastMessageJob::dispatch($raffle->tenant_id, [], self::resultsText($raffle, $winners), segment: $segment);
    }

    /** @param  Collection<int, RaffleWinner>  $winners */
    public static function resultsText(Raffle $raffle, Collection $winners): string
    {
        $lines = ['🎲 قرعه‌کشی «'.$raffle->title.'» انجام شد', '━━━━━━━━━━━━━━'];
        foreach ($winners as $winner) {
            $lines[] = RafflePrize::rankLabel((int) $winner->rank).': '.self::maskedName($winner->botUser);
        }
        $lines[] = '';
        $lines[] = 'از شرکت شما ممنونیم؛ منتظر قرعه‌کشی‌های بعدی باشید 🌱';

        return implode("\n", $lines);
    }

    /** «علی ***» — enough for the others to believe a real person won, not enough to find them. */
    public static function maskedName(?BotUser $user): string
    {
        $first = trim(explode(' ', trim((string) ($user?->first_name ?? '')))[0] ?? '');

        return ($first !== '' ? mb_substr($first, 0, 12) : 'کاربر').' ***';
    }

    private function prizeFor(Raffle $raffle, int $rank): ?array
    {
        foreach ($raffle->rankedPrizes() as $prize) {
            if ((int) ($prize['rank'] ?? 0) === $rank) {
                return $prize;
            }
        }

        return null;
    }

    // ── the scheduler ───────────────────────────────────────────────────

    /** @return Collection<int, Raffle> the raffles whose end time has passed and that have not been drawn */
    public function due(): Collection
    {
        return Raffle::withoutGlobalScopes()->forActiveTenant()
            ->whereIn('status', [Raffle::OPEN, Raffle::CLOSED])
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', now())
            ->orderBy('ends_at')
            ->get();
    }
}
