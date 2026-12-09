<?php

namespace App\Bot\Screens;

use App\Bot\BotHandlers;
use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Tenant;
use App\Services\OrderService;
use App\Services\Provisioning\ProvisioningService;
use App\Support\LocationChange;
use App\Support\MigrationTargets;
use App\Support\MoneyInFlight;
use App\Support\Num;
use App\Support\PaymentKeyboard;
use App\Support\ServiceView;
use App\Support\TransferRules;
use App\Support\Ui;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Moving a live service to a different node without the customer losing it.
 *
 * A customer whose server is slow, blocked or down wants a different one, and the alternative to this
 * screen is a support ticket that ends with an admin doing it by hand. The offered nodes are filtered
 * through the one sale predicate — active panel, saleable location, the buyer's audience, the panel's
 * remaining volume quota — because offering a move to a node that cannot be provisioned turns one
 * broken service into two.
 *
 * Two things it asks that a SALE does not, both in MigrationTargets:
 *
 *   · the candidates are the SHOP's nodes, not the ticks on the plan the customer bought — the
 *     backup-panel setup a seller reaches for is a second panel with its own catalogue, named
 *     however that seller named it, and the move could not see past the order's plan id;
 *   · «نمایش در فروشگاه» does not apply, because the backup panel is hidden from the catalogue by
 *     definition and is still exactly where the seller wants people to move to.
 *
 * The old account is only removed once the new one exists. Getting that order wrong leaves a paying
 * customer with nothing at all, which is worse than the slow node they were trying to escape.
 *
 * ── A move is not a discount ────────────────────────────────────────────────────────────────
 *
 * What it never used to ask is what the destination COSTS. The flat `location_change_price` was the
 * whole invoice, so on a shop that prices its nodes apart the cheap plan was a way to buy the dear
 * one: «۱۰ گیگ ویژه ۳۰ تومن … بعد تغییر لوکیشن بده به ۱۰ گیگ vip ۶۰ تومن». MigrationTargets now
 * returns the gap with every candidate and LocationChange says what this shop does about it — bill
 * it, shrink the volume by it, or not offer the node at all. See LocationChange.
 */
class ServiceMigrationScreen extends BotScreen
{
    /** The route terms last previewed to this customer — see moveTo(). */
    private const TERMS = 'move_terms';

    /** Are the terms on the customer's row the ones about to be applied? */
    private static function sameTerms(mixed $shown, array $terms): bool
    {
        return is_array($shown)
            && (int) ($shown['account'] ?? 0) === $terms['account']
            && (int) ($shown['location'] ?? 0) === $terms['location']
            && abs((float) ($shown['v'] ?? 0) - $terms['v']) < 0.0005
            && abs((float) ($shown['t'] ?? 0) - $terms['t']) < 0.0005
            && (($shown['c'] ?? null) === null) === ($terms['c'] === null)
            && abs((float) ($shown['c'] ?? 0) - (float) ($terms['c'] ?? 0)) < 0.0005;
    }

    /** What a customer is told when the terms they confirmed are not the ones now in force. */
    public static function termsChangedLine(string $destination): string
    {
        return "⚠️ شرایط انتقال به «{$destination}» تغییر کرده است.";
    }

    private function forgetTerms(BotUser $user): void
    {
        $meta = $user->meta ?? [];
        if (array_key_exists(self::TERMS, $meta)) {
            unset($meta[self::TERMS]);
            $user->update(['meta' => $meta]);
        }
    }

    // ── The rules, without Telegram (the mini app reads these too) ───────

    /**
     * Why this shop or this service cannot be moved at all, or null: the feature switch, then the
     * shop's hold.
     *
     * A move rebuilds the service on the target as ACTIVE, whatever stopped it here — so a service
     * the shop stopped (Account::shopHold) is not the customer's to move.
     *
     * @param  array{enabled: bool, max: int, fee: int, mode: string, window?: int}  $policy  LocationChange::policyFor()
     */
    public function gateRefusal(array $policy, Account $account): ?string
    {
        if (! $policy['enabled']) {
            return 'تغییر لوکیشن در این فروشگاه فعال نیست.';
        }
        if (($hold = $account->shopHold()) !== null) {
            return $hold === 'metered'
                ? 'این سرویس به دلیل اتمام موجودی کیف پول متوقف شده است. با شارژ کیف پول، سرویس خودکار دوباره وصل می‌شود.'
                : 'این سرویس از طرف فروشگاه متوقف شده (سفارش آن بازپرداخت شده است) و از اینجا فعال نمی‌شود. برای پیگیری با پشتیبانی در تماس باشید.';
        }

        return null;
    }

    /**
     * The per-service cap on moves, or null while there are moves left.
     *
     * @param  array{enabled: bool, max: int, fee: int, mode: string, window?: int}  $policy
     */
    public function capRefusal(array $policy, Account $account): ?string
    {
        $max = $policy['max'];
        $window = (int) ($policy['window'] ?? 0);

        return $max > 0 && LocationChange::movesUsed($account, $policy) >= $max
            ? "به سقف مجاز تغییر لوکیشن ({$max} بار".($window > 0 ? " در {$window} روز" : '').') رسیده‌اید.'
            : null;
    }

    /**
     * A move is priced against the plan the service was sold on, so a service with no plan has
     * nothing to price it from. Two quite different services arrive here that way and used to be told
     * the same six words: a free test (minted with `plan_id = null` by construction) and a config
     * handed out from the ready-made pool. «قابل تغییر لوکیشن نیست» is true of both and explains
     * neither — a customer on a test reads it as a fault and asks support.
     */
    public function planRefusal(Account $account): ?string
    {
        if ($account->order?->plan) {
            return null;
        }

        return ($account->order?->meta['trial'] ?? false)
            ? 'سرویس تست روی همان سروری که انتخاب کردید ساخته می‌شود و جابه‌جا نمی‌شود. برای انتخاب لوکیشن دیگر، یک سرویس تهیه کنید.'
            : 'این سرویس روی پلن مشخصی فروخته نشده، پس لوکیشن آن قابل تغییر نیست. با پشتیبانی در تماس باشید.';
    }

    /**
     * What one destination does to the service, on the axes the customer cares about.
     *
     * `keptGb` / `keptExpiry` / `keptHoldDays` are what arrives after a route's own coefficients
     * («🔀 قوانین انتقال»); `shrunkGb` is what the SHRINK mode would leave on a dearer node. The
     * picker's buttons and the mini app's list are both drawn from this.
     *
     * @param  array<string, mixed>  $target  one MigrationTargets entry
     * @param  array{enabled: bool, max: int, fee: int, mode: string, window?: int}  $policy
     * @return array{keptGb: ?float, keptExpiry: ?CarbonInterface, keptHoldDays: ?int, shrunkGb: ?float}
     */
    public function offerFor(array $target, Account $account, array $policy, ?float $remaining, ?int $held): array
    {
        // An unlimited service landing under a capped plan starts from THAT plan's volume.
        $remaining = $target['cap_gb'] ?? $remaining;

        return [
            'keptGb' => TransferRules::scaleVolume($remaining, $target['volume_ratio']),
            'keptExpiry' => $account->expires_at ? TransferRules::scaleExpiry($account->expires_at, $target['time_ratio']) : null,
            'keptHoldDays' => TransferRules::scaleHoldDays($held, $target['time_ratio']),
            'shrunkGb' => $target['gap'] > 0
                ? LocationChange::shrink($remaining, LocationChange::ratio($target['current'], $target['price']))
                : null,
        ];
    }

    /**
     * The terms of moving $account to location $locId for this customer, or null when that
     * destination is not one they may have.
     *
     * Re-resolves the destination rather than trusting the id: it travels from a screen that can be
     * days old. The fee is the shop's flat one through the reseller adjustment; the gap is the part
     * of the target the customer has not paid for, already priced on THEIR terms by MigrationTargets
     * (so not adjusted a second time); a route priced by its own coefficient comes back with no gap
     * and its two ratios, otherwise the shop mode decides — CHARGE bills the gap, SHRINK scales
     * volume.
     *
     * @param  array{enabled: bool, max: int, fee: int, mode: string, window?: int}  $policy
     * @return array<string, mixed>|null
     */
    public function termsFor(Tenant $tenant, BotUser $user, Account $account, int $locId, array $policy): ?array
    {
        $target = MigrationTargets::resolve($account, $locId, $tenant, $user);
        if (! $target) {
            return null;
        }
        $location = $target['location'];
        $fee = BotHandlers::resellerAdjustFor($user, LocationChange::feeTo($policy, $location));
        $gap = $policy['mode'] === LocationChange::CHARGE ? (int) $target['gap'] : 0;
        $ratio = (float) $target['volume_ratio'];
        $timeRatio = (float) $target['time_ratio'];
        $remaining = ProvisioningService::remainingGb($account);
        $held = TransferRules::heldDays($account, $account->currentPlan());
        // «نامحدود ← ۱۰ گیگ» is always shown and confirmed before the move, like a route's coefficient:
        // the customer is trading their unlimited volume for this server.
        $capGb = isset($target['cap_gb']) ? (float) $target['cap_gb'] : null;
        $changes = ($target['ruled'] && TransferRules::changes($remaining, $ratio, $account->expires_at, $held, $timeRatio))
            || $capGb !== null;
        $lines = $changes ? TransferRules::previewLines($remaining, $ratio, $account->expires_at, $timeRatio, $held, $capGb) : [];

        return [
            'target' => $target,
            'location' => $location,
            // Named the way the picker named it — the server, not the panel's inbound remark.
            'destination' => LocationChange::destination($location),
            'fee' => $fee,
            'gap' => $gap,
            'ratio' => $ratio,
            'timeRatio' => $timeRatio,
            'remaining' => $remaining,
            'capGb' => $capGb,
            'held' => $held,
            'changes' => $changes,
            'lines' => $lines,
            'preview' => $changes ? implode("\n", $lines)."\n" : '',
        ];
    }

    /**
     * The pending move order for these terms. Both halves are stamped on the ORDER rather than
     * recomputed at provision time: the price list can move between the tap and the payment, and what
     * the customer agreed to is what this row says — the invoice reads the amount off it, and
     * migrate() the volume.
     *
     * @param  array<string, mixed>  $terms  termsFor()
     */
    public function mintMoveOrder(Tenant $tenant, BotUser $user, Account $account, array $terms): Order
    {
        $target = $terms['target'];
        $gap = $terms['gap'];
        $ratio = $terms['ratio'];
        $timeRatio = $terms['timeRatio'];

        return Order::create([
            'tenant_id' => $tenant->id,
            'bot_user_id' => $user->id,
            // The plan the node was offered UNDER — the cheapest one that sells it, which for a move
            // onto another panel belongs to that panel's own catalogue. migrate() reads protocols and
            // inbound targets off this plan, and handing it the old panel's plan would ask the new
            // panel for inbound ids that are not its own. Volume and expiry still come from the
            // ACCOUNT, so the target plan's own figures are never sold to the customer.
            'plan_id' => $target['plan']->id,
            'type' => 'migrate',
            'status' => 'pending',
            'amount' => $terms['fee'] + $gap,
            'currency' => $tenant->currency ?? 'IRT',
            'meta' => array_filter([
                'account_id' => $account->id,
                'location_id' => $terms['location']->id,
                'migrate' => true,
                'location_gap' => $gap > 0 ? $gap : null,
                'volume_ratio' => abs($ratio - 1.0) > 0.0001 ? $ratio : null,
                'time_ratio' => abs($timeRatio - 1.0) > 0.0001 ? $timeRatio : null,
                // An unlimited service landing under a capped plan: the volume it starts from there.
                'cap_gb' => $terms['capGb'] ?? null,
                // Which of the two reasons scaled the service, for the report the customer gets.
                'transfer_rule' => $target['ruled'] ? true : null,
            ], fn ($v) => $v !== null),
        ]);
    }

    public function index(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }

        $policy = LocationChange::policyFor($context->tenant);
        if (($refusal = $this->gateRefusal($policy, $account)) !== null
            || ($refusal = $this->capRefusal($policy, $account)) !== null
            || ($refusal = $this->planRefusal($account)) !== null) {
            $context->bot->answerCallbackQuery(text: $refusal, show_alert: true);

            return;
        }

        $targets = MigrationTargets::forAccount($account, $context->tenant, $context->user());

        if ($targets->isEmpty()) {
            $context->bot->answerCallbackQuery(text: 'لوکیشن دیگری برای انتقال موجود نیست.', show_alert: true);

            return;
        }

        $fee = $policy['fee'];
        $remaining = ProvisioningService::remainingGb($account);
        $held = TransferRules::heldDays($account, $account->currentPlan());
        // How many nodes each server contributes, so the inbound is named only where it has to be.
        $perPanel = $targets->groupBy(fn (array $t) => (int) ($t['location']->panel_id ?? 0))->map->count();
        $kb = InlineKeyboardMarkup::make();
        $dearer = false;
        $ruled = false;
        $capped = false;
        foreach ($targets as $target) {
            $l = $target['location'];
            // The SERVER is what the customer is choosing between, and the server's name is the one
            // the seller wrote. A location's name is synced from the panel's own inbound remark —
            // «vless-tcp-443», «inbound-2» — which is the shop's plumbing showing through:
            // «نام اینباند رو سمت پنل داریم نمایش میدیم، اصلاً خوب نیست». So the panel names the
            // button, and the inbound is added only when that same server offers more than one node
            // and the buttons would otherwise be identical.
            $panelId = (int) ($l->panel_id ?? 0);
            $head = Ui::label(LocationChange::destination($l), 22);
            $nodeNote = ($perPanel[$panelId] ?? 1) > 1 ? ' · '.Ui::label((string) $l->name, 16) : '';
            // A dearer node says so ON the button, in the currency the mode charges it in — money
            // under CHARGE, gigabytes under SHRINK. The alternative is a customer who taps «آلمان»
            // expecting the free move they have made before and meets an invoice, or (worse, because
            // nothing announces it) half their volume.
            $priceNote = '';
            $offer = $this->offerFor($target, $account, $policy, $remaining, $held);
            if ($target['ruled']) {
                // A route with its own coefficient: the button says what arrives, on the axes it
                // changes, so «۱۰ گیگ» becoming «۸ گیگ» is never a surprise after the tap.
                $scaled = $offer['keptGb'];
                $holdAfter = $offer['keptHoldDays'];
                $priceNote = ($scaled !== null && $scaled !== $remaining ? ' · '.Ui::gb($scaled).' گیگ' : '')
                    .($target['time_ratio'] != 1.0 && $account->expires_at
                        ? ' · '.TransferRules::timeLeft($offer['keptExpiry'])
                        : '')
                    .($held !== null && $holdAfter !== $held ? ' · '.Num::persian((string) $holdAfter).' روز' : '');
                $ruled = $ruled || $priceNote !== '';
            } elseif (($target['cap_gb'] ?? null) !== null) {
                // An unlimited service onto a server only capped plans sell: the button says the
                // volume it arrives with, before anybody taps it.
                $priceNote = ' · '.Ui::gb((float) $offer['keptGb']).' گیگ'
                    .($target['gap'] > 0 && $policy['mode'] !== LocationChange::SHRINK ? ' · +'.number_format($target['gap']).' ت' : '');
                $capped = true;
                $dearer = $dearer || $target['gap'] > 0;
            } elseif ($target['gap'] > 0) {
                $shrunk = $offer['shrunkGb'];
                $priceNote = $policy['mode'] === LocationChange::SHRINK
                    ? ($shrunk !== null ? ' · '.Ui::gb($shrunk).' گیگ' : '')
                    : ' · +'.number_format($target['gap']).' ت';
                $dearer = true;
            }
            // A server with its own fee multiplier says what the move onto it costs; the header names
            // only the shop's base fee.
            if ($l->panel?->locationChangeMultiplier() !== 1.0) {
                $priceNote .= ' · هزینه '.number_format(BotHandlers::resellerAdjustFor($context->user(), LocationChange::feeTo($policy, $l))).' ت';
            }
            $kb->addRow(InlineKeyboardButton::make(
                trim(($l->flag ?? '').' '.$head).$nodeNote.$priceNote,
                callback_data: "svcmigrateto:{$account->id}:{$l->id}",
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "svc:{$account->id}"));

        // What a dearer node costs, said once in words, because the note on the button is a figure
        // without a reason. Only when one is actually on the list: on a shop whose nodes are all
        // priced alike this paragraph would be a rule about nothing.
        $upgradeNote = '';
        if ($dearer) {
            $upgradeNote = $policy['mode'] === LocationChange::SHRINK
                ? "\n♻️ لوکیشن گران‌تر رایگان است ولی حجم باقی‌مانده به‌نسبت قیمت کم می‌شود.\n"
                : "\n➕ برای لوکیشن گران‌تر، اختلاف قیمت به هزینهٔ تغییر اضافه می‌شود.\n";
        }
        if ($capped) {
            $upgradeNote .= "\n📦 سرورهای حجمی: حجم سرویس نامحدود همان حجمی می‌شود که روی دکمه نوشته شده و تمدید بعدی هم با همان پلن است.\n";
        }
        if ($ruled) {
            $upgradeNote .= "\n🔀 برای بعضی سرورها ضریب انتقال تعیین شده؛ حجم یا زمانی که به آن‌جا می‌رسد روی دکمه نوشته شده و قبل از تأیید هم نمایش داده می‌شود.\n";
        }

        $text = '🧩 تغییر لوکیشن سرویس '.Ui::accountName($account)."\n"
            .ServiceView::statusLine($account)."\n"
            .($fee > 0 ? '💵 هزینه تغییر: '.number_format($fee)." تومان\n" : "💵 تغییر لوکیشن رایگان است\n")
            .$upgradeNote
            ."\nلوکیشن مقصد را انتخاب کنید ("
            .($ruled ? 'جز مسیرهای دارای ضریب، ' : '')
            .($dearer && $policy['mode'] === LocationChange::SHRINK ? 'زمان' : 'حجم و زمان')
            .' باقی‌مانده حفظ می‌شود):';
        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * The chosen destination: straight to the invoice (or the free move), unless the route's own
     * coefficient changes what the customer has left — then they see «۱۰ گیگ ← ۸ گیگ» first and
     * confirm with `svcmigrateok:`, which re-enters here with `$confirmed`.
     */
    public function moveTo(BotContext $context, int $accountId, int $locId, bool $confirmed = false): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }
        $user = $context->user();

        $policy = LocationChange::policyFor($context->tenant);
        // Asked again on the tap, like the cap below: the picker or the confirm can be on screen from
        // before the meter or a refund stopped the service.
        if (($refusal = $this->gateRefusal($policy, $account)) !== null) {
            $context->bot->answerCallbackQuery(text: $refusal, show_alert: true);

            return;
        }

        // Re-ask the SAME question the picker asked — the loc id in callback_data is untrusted, so
        // without this a crafted svcmigrateto:{acc}:{loc} could move a service onto a reseller-only /
        // inactive / quota-spent panel the user was never offered (and, since migration is often
        // free, at no cost).
        $terms = $this->termsFor($context->tenant, $user, $account, $locId, $policy);
        if ($terms === null) {
            $context->bot->answerCallbackQuery(text: 'لوکیشن نامعتبر.', show_alert: true);

            return;
        }

        // The cap, asked again for the same reason the target is: index() refuses past it, but the
        // button that got here outlives the screen that drew it, and a service is only allowed so
        // many moves whichever message the tap came from.
        if (($refusal = $this->capRefusal($policy, $account)) !== null) {
            $context->bot->answerCallbackQuery(text: $refusal, show_alert: true);

            return;
        }

        $target = $terms['target'];
        $location = $terms['location'];
        $destination = $terms['destination'];
        $fee = $terms['fee'];
        $gap = $terms['gap'];
        $ratio = $terms['ratio'];
        $timeRatio = $terms['timeRatio'];
        $changes = $terms['changes'];
        $preview = $terms['preview'];

        // What the customer is confirming is the preview they were SHOWN, and `svcmigrateok:` has no
        // room to carry it — so the terms are kept on their row when the preview is drawn and
        // compared on the tap. A seller who edits (or deletes) the route while that message sits
        // in the chat must not have the old «۱۰ گیگ ← ۹ گیگ» button move the service at ×0.3, or at
        // the shop's SHRINK ratio the customer never saw.
        $shownTerms = ['account' => (int) $account->id, 'location' => (int) $location->id, 'v' => round($ratio, 3), 't' => round($timeRatio, 3),
            'c' => $terms['capGb'] !== null ? round((float) $terms['capGb'], 3) : null];
        $changed = false;
        if ($confirmed) {
            if (! $changes || ! self::sameTerms($user->meta[self::TERMS] ?? null, $shownTerms)) {
                if (! $changes) {
                    // The route lost its coefficient: what the customer confirmed no longer exists,
                    // and the move would now be priced by the shop's own rule. Back to the picker,
                    // which shows the new terms on its buttons.
                    $this->forgetTerms($user);
                    $context->bot->editMessageText(
                        text: self::termsChangedLine($destination)."\nلطفاً دوباره سرور مقصد را انتخاب کنید.",
                        reply_markup: InlineKeyboardMarkup::make()
                            ->addRow(InlineKeyboardButton::make('🔄 انتخاب سرور', callback_data: "svcmigrate:{$account->id}")),
                    );
                    $context->bot->answerCallbackQuery();

                    return;
                }
                $changed = true;
                $confirmed = false;
            }
        }

        if ($changes && ! $confirmed) {
            $user->update(['meta' => array_merge($user->meta ?? [], [self::TERMS => $shownTerms])]);
            $context->bot->editMessageText(
                text: "🧩 تغییر لوکیشن به «{$destination}»\n━━━━━━━━━━━━━━\n"
                    .($changed ? "⚠️ شرایط این انتقال همین حالا تغییر کرده؛ شرایط تازه را ببینید.\n" : '')
                    .($terms['capGb'] !== null && ! $target['ruled']
                        ? "📦 روی این سرور فقط پلن حجمی «{$target['plan']->name}» فروخته می‌شود؛ سرویس با حجم همان پلن منتقل می‌شود و تمدید بعدی هم با همین پلن است. بعد از انتقال:\n"
                        : "🔀 انتقال به این سرور ضریب دارد. بعد از انتقال:\n")
                    .$preview
                    .($fee > 0 ? '💵 هزینه تغییر: '.number_format($fee)." تومان\n" : "💵 انتقال رایگان است\n")
                    ."\nادامه می‌دهید؟",
                reply_markup: InlineKeyboardMarkup::make()
                    ->addRow(InlineKeyboardButton::make('✅ تأیید انتقال', callback_data: "svcmigrateok:{$account->id}:{$location->id}"))
                    ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "svcmigrate:{$account->id}")),
            );
            $context->bot->answerCallbackQuery();

            return;
        }

        // One move at a time per service, as the mini app does: a double tap on a free move minted two
        // orders before the first had landed, so the cap (counted only once a move lands) let both
        // through, and two moves of one service built two panel accounts and kept one. A move with
        // money already on its way — another move being built, a renewal not yet applied — waits for
        // it, because a move swaps the panel account that order is about to write to.
        $lock = Cache::lock('move:'.$account->id, 15);
        if (! $lock->get()) {
            $context->bot->answerCallbackQuery(text: 'درخواست قبلی شما در حال انجام است.', show_alert: true);

            return;
        }

        try {
            if (($held = MoneyInFlight::orderFor($account)) !== null) {
                $context->bot->answerCallbackQuery(text: MoneyInFlight::moveRefusal($held), show_alert: true);

                return;
            }

            $this->forgetTerms($user);
            $order = $this->mintMoveOrder($context->tenant, $user, $account, $terms);

            // Free migration: skip payment, provision immediately.
            if ($fee + $gap <= 0) {
                app(OrderService::class)->markPaid($order);
            }
        } finally {
            $lock->release();
        }

        if ($fee + $gap <= 0) {
            $context->bot->editMessageText(
                text: "🧩 در حال انتقال سرویس به «{$destination}»...\nلینک و کانفیگ جدید به‌زودی ارسال می‌شود.",
                reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'menu:services')),
            );
            $context->bot->answerCallbackQuery();

            return;
        }

        // The invoice itemises the two halves when there are two: a customer who knows the change fee
        // is 25 000 and is shown 55 000 will read it as a mistake unless the screen names the other
        // 30 000 — and «چرا این‌قدر شد؟» is exactly the ticket this feature was meant to prevent.
        $text = "🧩 تغییر لوکیشن به «{$destination}»\n"
            .($gap > 0
                ? '💵 هزینه تغییر: '.number_format($fee)." تومان\n"
                    .'➕ اختلاف قیمت لوکیشن: '.number_format($gap)." تومان\n"
                    .'💰 مجموع: '.number_format($fee + $gap)." تومان\n"
                : '💰 مبلغ: '.number_format($fee)." تومان\n")
            .($preview !== '' ? "\n".$preview : '')
            ."\nروش پرداخت را انتخاب کنید:";
        $context->bot->editMessageText(text: $text, reply_markup: PaymentKeyboard::forOrder($context->tenant, $order->id, "svc:{$account->id}"));
        $context->bot->answerCallbackQuery();
    }
}
