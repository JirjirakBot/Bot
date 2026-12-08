<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Jobs\LotterySpinRevealJob;
use App\Jobs\ProvisionAccountJob;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\WalletService;
use App\Support\BotText;
use App\Support\BuyGate;
use App\Support\CopyButton;
use App\Support\FairLottery;
use App\Support\Jalali;
use App\Support\NoticeAction;
use App\Support\Num;
use App\Support\OfferCode;
use App\Support\OnboardingGate;
use App\Support\PlanStock;
use App\Support\TrialPolicy;
use App\Support\Ui;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * The prize wheel.
 *
 * A spin costs a customer nothing and gives the shop a reason to be opened. The draw happens
 * server-side in one place, because a wheel whose outcome the client could influence is a wheel that
 * pays out whatever a determined customer wants.
 *
 * The customer sees neither the prizes nor their chances — only the result of their own spin. The
 * table the seller sets («🎲 حالت شانسی») is what the draw reads, and it stays on the seller's side:
 * a wheel that announces «۲٪» beside its big prize stops being a reason to open the shop.
 *
 * The cooldown is what makes it a game rather than a faucet: without one, the first person to find it
 * spins until they win the largest prize.
 */
class LotteryScreen extends BotScreen
{
    /** The wheel, with the spin one tap below — no prize list and no odds (see the class note). */
    public function index(BotContext $context): void
    {
        $shop = $this->source($context);
        $cfg = $shop->branding['lottery'] ?? [];
        if (empty($cfg['enabled'])) {
            $context->bot->answerCallbackQuery(text: 'گردونه شانس غیرفعال است.', show_alert: true);

            return;
        }

        $state = $this->status($context->tenant, $context->user());
        $winnable = $state['winnable'];
        $hours = $state['hours'];
        $next = $state['next'];

        $table = $winnable ? '🎁 با هر چرخش ممکن است جایزه ببرید.' : 'هنوز جایزه‌ای روی گردونه نیست.';
        // While the turn is not back yet, the last result stays on the wheel's page — the reveal is
        // shown by a queued job, and one that is late or lost must not leave a win unread.
        $last = $context->user()->meta['last_spin_prize'] ?? null;
        $lastLine = $next?->isFuture() && is_array($last)
            ? (FairLottery::isBlank($last) ? '🎯 نتیجهٔ آخرین چرخش: پوچ' : '🏆 جایزهٔ آخرین چرخش: '.FairLottery::label($last))
            : null;

        $context->bot->editMessageText(
            text: Ui::screen('🎰 گردونه شانس',
                'گردونه را بچرخانید و شانستان را امتحان کنید!',
                '',
                $table,
                '',
                $next?->isFuture()
                    ? '⏳ نوبت بعدی شما: '.Jalali::dateTime($next)
                    : '⏱ هر '.Num::persian((string) $hours).' ساعت یک‌بار می‌توانید بچرخانید.',
                ...($lastLine !== null ? [$lastLine] : []),
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('🎰 بچرخان!', callback_data: 'lotteryspin', style: Ui::PRIMARY))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'menu:main')),
        );
        $context->bot->answerCallbackQuery();
    }

    /** The spin itself. */
    public function play(BotContext $context): void
    {
        $shop = $this->source($context);
        $cfg = $shop->branding['lottery'] ?? [];
        if (empty($cfg['enabled'])) {
            $context->bot->answerCallbackQuery(text: 'گردونه شانس غیرفعال است.', show_alert: true);

            return;
        }

        $user = $context->user();
        // An invite-only shop's door first: a config won here is a free service, and the account it
        // builds is one BuyGate::invited() accepts as «already a customer» — a stranger's way in.
        if (! BuyGate::invited($context->bot, $context->tenant, $user)) {
            $context->bot->answerCallbackQuery();

            return;
        }
        // A spin can hand out a free service or wallet cash — the things the rules and the forced-join
        // channels stand in front of for a trial and the membership gift. Asked on the SPIN rather than
        // on the wheel's screen: looking is free, and an old «🎰 بچرخان!» skips the screen.
        if (! OnboardingGate::passes($context->bot, $context->tenant, $user, OnboardingGate::BUY, ['tap' => 'menu:lottery'])) {
            return;
        }
        $result = $this->spinFor($context->tenant, $user);

        if ($result['unavailable'] ?? false) {
            // Rolled back before anything was written: the spin is still theirs.
            $context->bot->answerCallbackQuery(text: 'جایزه‌ای که افتاد همین الان در دسترس نیست؛ نوبت شما مصرف نشد، دوباره بچرخانید.', show_alert: true);

            return;
        }
        if (! $result['allowed']) {
            $next = $result['next_at'];
            $context->bot->answerCallbackQuery(text: 'قبلاً چرخانده‌اید. نوبت بعدی '.$next->diffForHumans(), show_alert: true);

            return;
        }

        $prize = $result['prize'];
        $code = $result['code'];

        $msg = self::outcomeText($context->tenant, $prize, $code);

        $parse = $code !== null ? 'HTML' : null;

        // The reel turns and stops on this prize — in the queue, never in this request (see
        // LotterySpinRevealJob). The prize is already the customer's; only its showing waits.
        $messageId = $context->bot->messageId();
        $chatId = $context->bot->chatId();
        if (self::animates($shop) && $messageId !== null && $chatId !== null) {
            $symbol = LotterySpinRevealJob::symbolFor($prize, FairLottery::isBlank($prize));
            $context->bot->editMessageText(text: LotterySpinRevealJob::spinning(LotterySpinRevealJob::frames($symbol)[0]));
            $context->bot->answerCallbackQuery();
            LotterySpinRevealJob::dispatch((int) $context->tenant->id, $chatId, $messageId, $symbol, $msg, $parse, $code?->code);

            return;
        }

        $context->bot->editMessageText(
            text: "🎰 گردونه شانس\n\n{$msg}",
            reply_markup: self::resultKeyboard($code?->code),
            parse_mode: $parse,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * What the wheel's page says, with no Telegram update in it: whether it is on, whether anything
     * can be won, the cooldown and when the customer's next turn is. The odds and the prize list
     * stay out on purpose (see the class note) — `winnable` is the only thing said about them.
     *
     * `next` is the end of the cooldown whether or not it has passed; callers test isFuture().
     *
     * @return array{enabled: bool, winnable: bool, hours: int, next: ?Carbon}
     */
    public function status(Tenant $tenant, BotUser $user): array
    {
        $shop = OfferCode::source($tenant);
        $cfg = $shop->branding['lottery'] ?? [];

        // Only whether anything CAN be won is said: a wheel whose every prize is gone or given no
        // share pays the blank, and inviting a spin there would be a promise the draw cannot keep.
        $winnable = collect(FairLottery::odds($cfg, fn (array $prize) => self::available($shop, $prize)))
            ->contains(fn (array $outcome) => (int) $outcome['weight'] > 0 && ! FairLottery::isBlank($outcome['prize']));

        $hours = max(0, (int) ($cfg['cooldown_hours'] ?? 24));

        return [
            'enabled' => ! empty($cfg['enabled']),
            'winnable' => $winnable,
            'hours' => $hours,
            'next' => self::familyLastSpinAt(self::family($shop, $user))?->copy()->addHours($hours),
        ];
    }

    /**
     * One spin under the wheel's own rules — the bot's play() and the mini app both land here, so the
     * cooldown, the draw and the prize hand-over have one definition. The shop's switch and the
     * caller's gates (invite door, rules, channels) are the caller's to ask first.
     *
     * @return array{allowed: bool, prize: array|null, code: mixed, next_at: Carbon|null, order?: Order|null, unavailable?: bool}
     */
    public function spinFor(Tenant $tenant, BotUser $user): array
    {
        $shop = OfferCode::source($tenant);
        $cfg = $shop->branding['lottery'] ?? [];

        return $this->spin(
            $user,
            FairLottery::normalize($cfg['prizes'] ?? []),
            max(0, (int) ($cfg['cooldown_hours'] ?? 24)),
            // A reseller's bot sells the parent's catalogue, so a coupon it hands out has to belong to
            // the tenant whose discounts the checkout reads. OfferCode::source resolves that.
            tenant: $shop,
            odds: FairLottery::odds($cfg, fn (array $prize) => self::available($shop, $prize)),
        );
    }

    /**
     * The words for a spin's outcome: the won code (it has to be COPYABLE — a code the customer must
     * retype off their screen is a code most of them will not use, which turns the cheap prize back
     * into an expensive one), a free service, wallet cash, or the blank.
     */
    public static function outcomeText(Tenant $tenant, array $prize, mixed $code): string
    {
        if ($code !== null) {
            return '🎉 تبریک! شما '.FairLottery::label($prize)." بردید.\n\n"
                ."🎟 کد شما: <code>{$code->code}</code>\n"
                .'⏳ تا '.Jalali::date($code->expires_at).' معتبر است — هنگام خرید، «کد تخفیف دارم» را بزنید.'
                // Said with the prize, not discovered at the invoice: a code refused there with no
                // warning reads as a prize that was never real.
                ."\n👤 این کد فقط برای خود شماست"
                .($code->min_amount ? ' و روی سفارش‌های '.number_format((int) $code->min_amount).' تومان به بالا اعمال می‌شود.' : '.');
        }
        if ($prize['kind'] === FairLottery::CONFIG) {
            return BotText::get($tenant, 'lottery_config_won', ['prize' => FairLottery::label($prize)]);
        }
        if (! FairLottery::isBlank($prize)) {
            return '🎉 تبریک! شما '.FairLottery::label($prize).' بردید که به کیف پولتان اضافه شد.';
        }

        return '😔 این بار برنده نشدید. بعداً دوباره امتحان کنید!';
    }

    /**
     * «💵 حداقل سفارش برای کد جایزه» — the smallest order a won code may go on, or null for none.
     *
     * A prize as large as the shop's cheapest order is that order for free, every time it is won:
     * a 30,000 code paid a whole 30-day add-days order, again and again. The figure is the shop's
     * to choose (LotteryAdminScreen); nothing is assumed for a shop that has not set one.
     */
    public static function codeMinOrder(Tenant $shop): ?int
    {
        $min = (int) ($shop->branding['lottery']['code_min_order'] ?? 0);

        return $min > 0 ? $min : null;
    }

    /**
     * Does this shop's wheel turn on screen? On unless its owner switched it off («🎞 انیمیشن
     * چرخش»); the config switch is for the test suite, whose taps read the result off the tap.
     */
    public static function animates(Tenant $shop): bool
    {
        return (bool) config('services.telegram.lottery_animation', true)
            && (bool) ($shop->branding['lottery']['animate'] ?? true);
    }

    /**
     * The buttons under a result. A WON code leaves by a fresh message, not over this one: the prize
     * says «هنگام خرید، "کد تخفیف دارم" را بزنید» — and the only way to go and buy was «بازگشت»,
     * which redrew the menu over the code on the way there. A prize that vanishes before it can be
     * spent is not a prize. With nothing to keep (a wallet credit, a blank) ordinary navigation is
     * fine.
     */
    public static function resultKeyboard(?string $code): InlineKeyboardMarkup
    {
        $kb = InlineKeyboardMarkup::make();
        if ($code !== null) {
            CopyButton::addTo($kb, CopyButton::code($code));
        }

        return $kb->addRow($code !== null
            ? NoticeAction::button('🔙 بازگشت', 'menu:main')
            : InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'menu:main'));
    }

    /**
     * Can this prize be handed out right now? Only a config can be missing: its plan may have been
     * deleted, switched off or sold out since the seller put it on the wheel. Such a prize leaves the
     * table the customer is shown and the draw reads alike, rather than being «won» and then failing.
     */
    public static function available(Tenant $shop, array $prize): bool
    {
        return ($prize['kind'] ?? null) !== FairLottery::CONFIG || self::prizePlan($shop, $prize) !== null;
    }

    /** The shop's plan behind a config prize, when it can still be given. */
    private static function prizePlan(Tenant $shop, array $prize): ?Plan
    {
        $plan = Plan::where('tenant_id', $shop->id)->where('is_active', true)->find((int) ($prize['plan_id'] ?? 0));

        return $plan && ! PlanStock::soldOut($plan) ? $plan : null;
    }

    /** When this customer last spun — the column, or the meta stamp written before it existed. */
    private static function lastSpinAt(BotUser $user): ?Carbon
    {
        $lastAt = $user->last_lottery_spin_at;
        if ($lastAt === null) {
            $legacy = $user->meta['last_spin'] ?? null;
            if (is_string($legacy) && $legacy !== '') {
                try {
                    $lastAt = Carbon::parse($legacy);
                } catch (Throwable) {
                    $lastAt = null;
                }
            }
        }

        return $lastAt;
    }

    /**
     * Every bot_users row this PERSON has across the shop family — the shop's bot and each reseller's.
     *
     * The wheel a reseller's bot shows is the parent's, so its cooldown is one cooldown for the human,
     * not one per chat window: counted per row, the parent's bot and every sub-bot were a fresh spin
     * each. The family is TrialPolicy's list, the one gift cards and free tests are rationed across.
     * Ordered by id so two spins locking it in two bots take the rows in the same order.
     *
     * @return Collection<int, BotUser>
     */
    private static function family(Tenant $shop, BotUser $user, bool $lock = false): Collection
    {
        return BotUser::acrossTenants()
            ->whereIn('tenant_id', array_values(array_unique([...TrialPolicy::familyIds($shop), (int) $user->tenant_id])))
            ->where('telegram_id', $user->telegram_id)
            ->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->get();
    }

    /** @param  iterable<BotUser>  $rows  the latest spin on any of them */
    private static function familyLastSpinAt(iterable $rows): ?Carbon
    {
        $latest = null;
        foreach ($rows as $row) {
            $at = self::lastSpinAt($row);
            if ($at !== null && ($latest === null || $at->greaterThan($latest))) {
                $latest = $at;
            }
        }

        return $latest;
    }

    /**
     * Atomically enforce cooldown, draw a prize, record the spin and hand the prize over. The row
     * lock prevents simultaneous callback deliveries from winning twice.
     *
     * `$odds` is the table to draw from (FairLottery::odds); without it the prizes are drawn with
     * equal odds, as the wheel always did. The picker is for tests: it receives the table's total
     * weight — the prize count, on an equal wheel — and returns a roll below it.
     *
     * @return array{allowed: bool, prize: array|null, code: mixed, next_at: Carbon|null, order?: Order|null, unavailable?: bool}
     */
    private function spin(
        BotUser $user,
        array $prizes,
        int $cooldownHours,
        ?callable $picker = null,
        ?Tenant $tenant = null,
        ?array $odds = null,
    ): array {
        $tenant ??= $user->tenant;
        $odds ??= FairLottery::odds(['prizes' => $prizes]);

        return DB::transaction(function () use ($user, $odds, $cooldownHours, $picker, $tenant): array {
            // The whole family's rows, locked together: a spin in the parent's bot and one in a
            // reseller's bot at the same instant must queue behind each other, not each read its
            // own row's cooldown as free.
            $family = self::family($tenant, $user, lock: true);
            $locked = $family->first(fn (BotUser $row) => (int) $row->id === (int) $user->id
                && (int) $row->tenant_id === (int) $user->tenant_id);
            if ($locked === null) {
                throw (new ModelNotFoundException)->setModel(BotUser::class, [$user->id]);
            }

            // Re-read the shop's switch under the same transaction. Checking it only in index()
            // let a tap that already passed the button pay after the admin had turned the wheel off.
            $shop = Tenant::whereKey($tenant->id)->lockForUpdate()->first();
            $lottery = $shop?->branding['lottery'] ?? null;
            if (is_array($lottery) && empty($lottery['enabled'])) {
                return ['allowed' => false, 'prize' => null, 'code' => null, 'next_at' => now()];
            }

            $nextAt = self::familyLastSpinAt($family)?->copy()->addHours(max(0, $cooldownHours));
            if ($nextAt?->isFuture()) {
                return ['allowed' => false, 'prize' => null, 'code' => null, 'next_at' => $nextAt];
            }

            $prize = FairLottery::pick($odds, $picker);

            // A config is looked up BEFORE the spin is consumed: its plan may have gone between the
            // screen and the tap, and a spin spent on a prize that cannot be built is a spin stolen.
            $plan = null;
            if ($prize['kind'] === FairLottery::CONFIG && ($plan = self::prizePlan($tenant, $prize)) === null) {
                return ['allowed' => false, 'prize' => null, 'code' => null, 'next_at' => null, 'unavailable' => true];
            }

            // Cooldown lives on its own column so a concurrent `meta` merge cannot wipe it and
            // unlock another paid spin. Prize shape stays in meta for «what did I win?» copy.
            $locked->forceFill(['last_lottery_spin_at' => now()])->save();
            $locked->update(['meta' => array_merge($locked->meta ?? [], [
                'last_spin' => now()->toIso8601String(),
                'last_spin_prize' => $prize,
            ])]);

            // Cash goes to the wallet; a coupon is MINTED here, and a config's order is created here,
            // inside the same transaction that consumed the spin. Doing either afterwards would mean a
            // crash between the two hands the customer a used-up cooldown and no prize.
            $code = null;
            $order = null;
            if ($prize['kind'] === FairLottery::DISCOUNT) {
                // The winner's, and nobody else's: a prize code that any account could spend was
                // won on one account and typed into another's invoice. And only on an order of at
                // least the shop's «حداقل سفارش» — read off the row locked above, like the switch.
                $minOrder = self::codeMinOrder($shop ?? $tenant);
                $code = $prize['type'] === 'percent'
                    ? OfferCode::issuePercent($tenant, 'WIN', (int) $prize['value'], (int) $prize['days'], for: $locked, minAmount: $minOrder)
                    : OfferCode::issueFixed($tenant, 'WIN', (int) $prize['value'], (int) $prize['days'], for: $locked, minAmount: $minOrder);
            } elseif ($prize['kind'] === FairLottery::CONFIG) {
                // The raffle's plan-prize shape: a zero-toman PAID order the provisioning job builds —
                // or takes from a product's stock — and delivers. Created directly as paid, so
                // markPaid() never runs: no reseller wholesale charge, no referral commission, no
                // cashback. On the customer's own shop (a reseller's bot included), for the plan of
                // the shop whose wheel it is.
                $order = Order::create([
                    'tenant_id' => $locked->tenant_id,
                    'bot_user_id' => $locked->id,
                    'plan_id' => $plan->id,
                    'type' => 'new',
                    'status' => 'paid',
                    'amount' => 0,
                    'currency' => $shop?->currency ?? 'IRT',
                    'meta' => ['wheel_prize' => true],
                ]);
                // After commit: the job must find the order, and a rolled-back spin must build nothing.
                ProvisionAccountJob::dispatch($order->id)->afterCommit();
            } elseif ((int) $prize['amount'] > 0) {
                app(WalletService::class)->credit($locked, (int) $prize['amount'], 'adjustment', 'Lottery win');
            }

            return ['allowed' => true, 'prize' => $prize, 'code' => $code, 'next_at' => null, 'order' => $order];
        });
    }
}
