<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Jobs\ProvisionAccountJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Support\ButtonGrid;
use App\Support\BuyGate;
use App\Support\Exemptions;
use App\Support\Num;
use App\Support\OfferCode;
use App\Support\OnboardingGate;
use App\Support\PanelDisplay;
use App\Support\ResellerCatalog;
use App\Support\TrialPolicy;
use App\Support\Ui;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Claiming a free test — on a SERVER the customer picks from the ones the seller opened for testing.
 *
 * The test used to be a single tap onto one admin-pinned node, which decided two separate things at
 * once and got both wrong. A customer wants to know whether a given server works from their network,
 * and a seller needs to say which servers a free account may be created on at all — those are not the
 * same question, and neither is «which plan».
 *
 * The distinction is a licensing one, not a preference: a panel bought on a per-user licence cannot
 * carry free accounts, so a shop adds a cheap panel and points tests at that. TrialScreen is where
 * the seller ticks the panels; this screen shows exactly those, and nothing else.
 *
 * ── Every rule is re-checked on the claim, not just on the list ──────────────────────────────
 *
 * The panel id arrives in callback data from a message that stays on the customer's phone forever, so
 * the list is a suggestion and the claim is the decision: the panel must still be open for testing,
 * still active, still of an audience this buyer belongs to — and the cap and the one-test-per-server
 * rule are asked again under a row lock, because the test button is the most-tapped thing in a new
 * shop and two taps in the same second would otherwise mint two free accounts.
 */
class TrialScreenCustomer extends BotScreen
{
    /** The test menu: what a test gives, how many are left, and which server to try. */
    public function claim(BotContext $context): void
    {
        if (! $this->available($context)) {
            return;
        }

        $user = $context->user();
        $source = $this->source($context);
        $settings = TrialPolicy::settings($source);
        $state = $this->menuState($context->tenant, $user);
        $panels = $state['panels'];
        $exempt = $state['exempt'];
        $repeats = $state['repeats'];
        $tested = $state['tested'];

        if ($panels->isEmpty()) {
            $context->bot->answerCallbackQuery(text: 'در حال حاضر سروری برای تست باز نیست.', show_alert: true);

            return;
        }

        // The cap is checked here too, with no panel in hand: a customer who has used their whole
        // allowance should be told so instead of being shown a menu that refuses every item.
        if ($state['refusal'] !== null) {
            $context->bot->answerCallbackQuery(text: $state['refusal'], show_alert: true);

            return;
        }

        $kb = InlineKeyboardMarkup::make();
        foreach ($panels as $panel) {
            $done = in_array((int) $panel->id, $tested, true);
            $own = TrialPolicy::forPanel($source, $panel);
            // A server with its own allowance says so on its own button. Without it the header
            // promises one figure and the account arrives with another, which reads as a shop that
            // gave less than it advertised.
            // Whatever this server will REALLY hand out, whether the seller set it or the panel's own
            // limits decided it — see panelEffectivelyDiffers().
            $note = TrialPolicy::panelEffectivelyDiffers($source, $panel)
                ? ' — '.Ui::gb($own['gb']).' گیگ · '.Ui::duration($own['days'], $own['hours'])
                : '';
            // The seller's colour and emoji for this server («پشتیبانی از نام رنگی پنل در بخش تست») —
            // except on one already tested, where ✅ is the thing the customer needs to read.
            $kb->addRow(InlineKeyboardButton::make(
                ($done ? '✅ '.Ui::label((string) $panel->name, 28) : PanelDisplay::label($panel, 28)).($done ? ' (تست‌شده)' : $note),
                callback_data: "trialpanel:{$panel->id}",
                style: $done ? null : PanelDisplay::style($panel, $context->tenant),
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'menu:main'));

        $remaining = $state['remaining'];
        $tailored = $panels->contains(fn (Panel $panel) => TrialPolicy::panelEffectivelyDiffers($source, $panel));
        $lines = $tailored
            ? ['📊 حجم و مدت تست برای هر سرور متفاوت است — روی دکمهٔ هر سرور نوشته شده.']
            : [
                Ui::field('📊', 'حجم تست', Ui::gb($settings['gb']).' گیگ'),
                Ui::field('⏱', 'مدت تست', Ui::duration($settings['days'], $settings['hours'])),
            ];
        $lines[] = match (true) {
            $exempt => Ui::field('🎟', 'سهم تست شما', '🆓 بدون محدودیت (معاف)'),
            $remaining === null => Ui::field('🎟', 'سهم تست شما', 'از هر سرور یک تست'),
            default => Ui::field('🎟', 'تست باقی‌مانده', Num::persian((string) $remaining)),
        };
        if ($repeats > 0) {
            $lines[] = Ui::field('🎁', 'تست اضافه (روی هر سروری)', Num::persian((string) $repeats));
        }
        if ($settings['window'] > 0) {
            $lines[] = Ui::field('♻️', 'بازنشانی', 'هر '.Num::persian((string) $settings['window']).' روز');
        }
        $lines[] = '';
        $lines[] = 'سروری که می‌خواهید تست کنید را انتخاب کنید 👇';

        $context->bot->editMessageText(text: Ui::screen('🎁 تست رایگان', ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * Build the test on the chosen server — and, under «انتخاب مشتری», on the location they picked.
     *
     * `$locationId` arrives only from the location picker below, and like the panel id it comes from
     * a message that stays on the customer's phone: it is re-checked against the server's CURRENT
     * trial locations, never trusted. Under any other mode it is ignored — the seller has since
     * decided where tests go, and that decision is the one to build.
     */
    public function claimPanel(BotContext $context, int $panelId, ?int $locationId = null): void
    {
        if (! $this->available($context)) {
            return;
        }

        $user = $context->user();
        $result = $this->claimFor($context->tenant, $user, $panelId, $locationId, $context->bot->messageId());

        switch ($result['status']) {
            case 'ok':
                break;
            case 'pick_location':
                $this->pickLocation($context, $result['panel'], $result['pool']);

                return;
            case 'location_gone':
                $context->bot->answerCallbackQuery(text: $result['message'], show_alert: true);
                if ($result['pool']->count() > 1) {
                    $this->pickLocation($context, $result['panel'], $result['pool']);
                }

                return;
            default:
                $context->bot->answerCallbackQuery(text: $result['message'], show_alert: true);

                return;
        }

        $panel = $result['panel'];
        $targets = $result['targets'];
        $settings = $result['settings'];

        $context->bot->editMessageText(
            text: Ui::screen(
                '🎁 تست رایگان در حال آماده‌سازی',
                Ui::field('🖥', 'سرور', Ui::label((string) $panel->name, 40)),
                Ui::field('📍', $targets->count() > 1 ? 'لوکیشن‌ها' : 'لوکیشن', $this->names($targets)),
                Ui::field('📊', 'حجم', Ui::gb($settings['gb']).' گیگ'),
                Ui::field('⏱', 'مدت', Ui::duration($settings['days'], $settings['hours'])),
                '',
                'لینک و کانفیگ به‌زودی همین‌جا ارسال می‌شود.',
            ),
            reply_markup: $this->backTo('menu:main', '🏠 منوی اصلی'),
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * The decision behind a test claim, with no Telegram update in it — the bot's claimPanel and the
     * mini app's trialClaim both ask THIS, so «once per server», the cap, the family-wide lock and
     * the location rules have one definition.
     *
     * Everything below is the body claimPanel used to carry, moved unchanged apart from the answers:
     * where it popped an alert it now returns a status and the refusal sentence, and the bot (or the
     * app) shows it. The gates a CALLER owns — the shop switch, the invite door, rules and channels,
     * the phone number — are asked before this, as available() does for the bot.
     *
     * `$progressMessageId` is the bot message the provisioning job edits with its progress bar; the
     * mini app has none and passes null.
     *
     * @return array{status: string, message?: string, panel?: Panel, pool?: Collection<int, Location>, targets?: Collection<int, Location>, settings?: array, order?: Order}
     *                                                                                                                                                                        status is one of: ok, unavailable, refused, no_location, pick_location, location_gone, busy, denied
     */
    public function claimFor(Tenant $tenant, BotUser $user, int $panelId, ?int $locationId = null, ?int $progressMessageId = null): array
    {
        $source = OfferCode::source($tenant);

        $panel = $this->testablePanelsFor($tenant, $user)->first(fn (Panel $p) => (int) $p->id === $panelId);
        if (! $panel) {
            return ['status' => 'unavailable', 'message' => 'این سرور برای تست در دسترس نیست.'];
        }

        // Asked on the claim, not carried from the menu: the exemption may have been taken away since.
        $exempt = $this->exemptFor($tenant, $user);
        $refusal = TrialPolicy::refusal($source, $user, $panelId);
        if ($refusal !== null && ! $exempt) {
            return ['status' => 'refused', 'message' => $refusal];
        }
        // Recorded only when the exemption actually did something — a test inside the allowance is
        // an ordinary test, and an audit row for it would bury the ones that matter.
        $bypassed = $refusal !== null;

        // WHERE on this server — «📍 لوکیشن تست». Every candidate is sellable AND pinnable (see
        // TrialPolicy::trialLocations): an empty external_ref reads as «every inbound» to the
        // Marzban and 3x-ui adapters, so it is never one of them, in any mode.
        $pool = TrialPolicy::locationsFor($source, $panel);
        if ($pool->isEmpty()) {
            return ['status' => 'no_location', 'message' => 'این سرور فعلاً لوکیشن فعالی برای تست ندارد.'];
        }

        $targets = $pool;
        if (TrialPolicy::effectiveLocationMode($source, $panel) === TrialPolicy::LOC_CHOOSE) {
            if ($locationId === null && $pool->count() > 1) {
                return ['status' => 'pick_location', 'panel' => $panel, 'pool' => $pool];
            }
            if ($locationId !== null) {
                // A pick the customer made is honoured or refused — never silently swapped for
                // another location because the one they tapped has since closed.
                $picked = $pool->first(fn (Location $l) => (int) $l->id === $locationId);
                if (! $picked) {
                    return [
                        'status' => 'location_gone',
                        'message' => 'این لوکیشن دیگر برای تست در دسترس نیست؛ یکی دیگر را انتخاب کنید.',
                        'panel' => $panel,
                        'pool' => $pool,
                    ];
                }
                $targets = collect([$picked]);
            }
        }

        $location = $targets->first();

        // The allowance of the server the customer actually picked. `settings()` here would build
        // every test to the shop default and quietly ignore a per-server figure the seller set —
        // the whole point of which is that some servers cannot afford the default.
        $settings = TrialPolicy::forPanel($source, $panel);

        // The claim, serialised across the WHOLE SHOP FAMILY and then re-counted inside.
        //
        // The row lock alone was not the guarantee it looked like. It locked this bot's BotUser row
        // and recounted `own($locked)` — this account's marks — while the allowance being enforced
        // spans the family: the same person has a separate row in the seller's bot and in every
        // reseller's white-label bot, so two taps in two bots locked two different rows, each
        // counted one account, and each found the allowance free. The family check in refusal() ran
        // before both of them and saw nothing yet.
        //
        // So the serialisation is keyed on the person (Telegram id + family root) rather than on the
        // row, and the count inside is the family-wide one. The row lock stays: it is what makes the
        // stamp itself safe against anything that does not go through this door.
        // (ProvisionAccountJob::failed() rolls the mark back, so a failed test can be taken again.)
        $lock = Cache::lock(TrialPolicy::claimLock($source, $user), 10);

        if (! $lock->get()) {
            return ['status' => 'busy', 'message' => 'درخواست قبلی شما در حال بررسی است؛ چند لحظه دیگر دوباره تلاش کنید.'];
        }

        try {
            $order = DB::transaction(function () use ($user, $source, $tenant, $location, $targets, $settings, $panelId, $exempt, &$bypassed): ?Order {
                $locked = BotUser::whereKey($user->id)->lockForUpdate()->first();
                if (! $locked) {
                    return null;
                }

                // The SAME question refusal() asked a moment ago, asked again under the lock — and
                // asked THROUGH refusal(), not re-implemented beside it. This block used to carry its
                // own copy of the per-server rule, without the «only when there is no cap» half, so a
                // one-server shop with «۱۰ تست» refused every second test here after refusal() had
                // just allowed it. Two copies of a rule is how one of them is wrong.
                if (TrialPolicy::refusal($source, $locked, $panelId) !== null) {
                    if (! $exempt) {
                        return null;
                    }
                    $bypassed = true;
                }

                $locked->forceFill(['meta' => TrialPolicy::stamp($locked, $panelId)])->save();

                return Order::create([
                    'tenant_id' => $tenant->id,
                    'bot_user_id' => $user->id,
                    'plan_id' => null,
                    'type' => 'new',
                    'status' => 'paid',
                    'amount' => 0,
                    'currency' => $tenant->currency ?? 'IRT',
                    'meta' => [
                        'trial' => true,
                        'trial_panel_id' => $panelId,
                        // The first target stays the account's home node; the full list is what
                        // the provisioner attaches the ONE account to (see ProvisioningService).
                        'location_id' => $location->id,
                        'trial_location_ids' => $targets->map(fn (Location $l) => (int) $l->id)->values()->all(),
                        'trial_gb' => $settings['gb'],
                        'trial_days' => $settings['days'],
                        'trial_hours' => $settings['hours'],
                    ] + ($bypassed ? ['trial_exempt' => true] : []),
                ]);
            });
        } finally {
            // Released whatever happened — a throw here must not lock the customer out of their own
            // trial for the length of the lock's TTL.
            $lock->release();
        }

        if (! $order) {
            return [
                'status' => 'denied',
                'message' => TrialPolicy::refusal($source, $user->fresh() ?? $user, $panelId) ?? 'شما قبلاً از تست رایگان استفاده کرده‌اید.',
            ];
        }

        if ($bypassed) {
            AuditLog::record($tenant->id, 'order.exempt_trial', (int) $user->telegram_id, $order, [
                'kind' => Exemptions::TRIAL,
                'panel_id' => $panelId,
                'tracking' => (string) $order->tracking_number,
            ]);
        }

        // The screen below IS the waiting message: the job edits it with the progress bar as the
        // account is built (ProvisionProgress), and removes it once the config is delivered. Stamped
        // BEFORE the dispatch — on a sync queue the job runs right here.
        if ($progressMessageId) {
            $order->stampMeta(['progress_msg' => (int) $progressMessageId]);
        }

        ProvisionAccountJob::dispatch($order->id);

        return ['status' => 'ok', 'order' => $order, 'panel' => $panel, 'targets' => $targets, 'settings' => $settings];
    }

    /**
     * «انتخاب مشتری»: which of this server's locations the test goes on. Nothing is claimed yet —
     * the allowance is spent only when a location is tapped, so backing out costs nothing.
     *
     * @param  Collection<int, Location>  $pool
     */
    private function pickLocation(BotContext $context, Panel $panel, Collection $pool): void
    {
        $kb = ButtonGrid::addTo(InlineKeyboardMarkup::make(), $pool->map(fn ($location) => InlineKeyboardButton::make(
            '📍 '.Ui::label((string) $location->name, 30),
            callback_data: "trialloc:{$panel->id}:{$location->id}",
        ))->values()->all());
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'menu:trial'));

        $context->bot->editMessageText(
            text: Ui::screen(
                '🎁 تست رایگان — '.Ui::label((string) $panel->name, 30),
                'لوکیشنی که می‌خواهید تست کنید را انتخاب کنید 👇',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** @param  Collection<int, Location>  $locations */
    private function names(Collection $locations): string
    {
        $names = $locations->take(6)->map(fn (Location $l) => Ui::label((string) $l->name, 24))->implode('، ');

        return $locations->count() > 6 ? $names.' و '.Num::persian((string) ($locations->count() - 6)).' مورد دیگر' : $names;
    }

    /**
     * What the test menu is built from, with no Telegram update in it — the bot's menu and the mini
     * app's trial page both read THIS, so «done», «remaining» and the exemption are one answer.
     *
     * `tested` is the set of servers shown as closed. «تست‌شده» marks a server the customer may NOT
     * test again — which is only true under the per-server rule, i.e. with no cap. Under a numeric
     * cap a tested server is still open, and a ✅ on it read as «closed» to a customer who still had
     * nine tests left. A «🎁 تست اضافه» reopens every tested server until it is spent, so nothing is
     * closed then. `refusal` is the cap asked with no panel in hand; an exempt customer skips it
     * («معافیت از محدودیت تست» — the switch, the phone gate and the servers on offer still apply).
     *
     * @return array{panels: Collection<int, Panel>, exempt: bool, refusal: ?string, repeats: int, tested: list<int>, remaining: ?int}
     */
    public function menuState(Tenant $tenant, BotUser $user): array
    {
        $source = OfferCode::source($tenant);
        // In a reseller's bot, in the order they arranged their servers (ResellerCatalog) — as the buy menu.
        $panels = ResellerCatalog::ordered($tenant, 'panel', $this->testablePanelsFor($tenant, $user));
        $exempt = $this->exemptFor($tenant, $user);

        $perServer = ! $exempt && TrialPolicy::settings($source)['max'] === TrialPolicy::UNLIMITED;
        $repeats = $perServer ? (int) TrialPolicy::repeatsLeft($source, $user) : 0;

        return [
            'panels' => $panels,
            'exempt' => $exempt,
            'refusal' => $exempt ? null : TrialPolicy::refusal($source, $user),
            'repeats' => $repeats,
            'tested' => $perServer && $repeats === 0 ? $this->testedPanelIds($source, $user) : [],
            'remaining' => TrialPolicy::remaining($source, $user),
        ];
    }

    /** Is this person exempt from the per-person test caps in this bot, right now? */
    public function exemptFor(Tenant $tenant, BotUser $user): bool
    {
        return Exemptions::allows($tenant, $user, Exemptions::TRIAL) !== null;
    }

    /**
     * Why this shop gives no tests at all, or null.
     */
    public static function closedReason(Tenant $tenant): ?string
    {
        return ! $tenant->switch('trial', true) ? 'تست رایگان غیرفعال است.' : null;
    }

    /** Is the shop giving tests at all, and has this customer met its terms of entry? */
    private function available(BotContext $context): bool
    {
        if (($closed = self::closedReason($context->tenant)) !== null) {
            $context->bot->answerCallbackQuery(text: $closed, show_alert: true);

            return false;
        }

        // The onboarding gate at the purchase stage: a free test is something the shop GIVES, so its
        // terms apply to it as they do to a sale — the invite-only door first, as requireBuyer() asks
        // it. Without it a stranger turned away at /start tapped an old «🎁 تست رایگان» (or one on a
        // broadcast), and the account the test created then admitted them: BuyGate::invited() takes
        // «has an account» as «already a customer».
        return BuyGate::invited($context->bot, $context->tenant, $context->user())
            && OnboardingGate::passes($context->bot, $context->tenant, $context->user(), OnboardingGate::BUY, ['tap' => 'menu:trial'])
            && BuyGate::sharedPhone($context->bot, $context->tenant, $context->user(), 'trial');
    }

    /**
     * The servers this customer may open a test on.
     *
     * The seller's own list first — `trial.panels`, empty meaning «all of them» — then the same
     * audience scoping the buy flow uses, so a retail customer is never offered a reseller-only panel
     * and a reseller's white-label bot never shows a panel its owner hid from them. A panel with no
     * sellable location is dropped: there would be nothing to build the account on.
     *
     * And a panel whose sellable-volume quota is spent, because a free gigabyte comes out of the same
     * bought package a sold one does — «بعد از اتمام حجم تعیین‌شده از داخل فروشگاه پنهان بشه و
     * همین‌طور تستش مخفی بشه». This is the one clause that is NOT the shop's: «نمایش در فروشگاه» is
     * deliberately not read here (the trial has its own list, see TrialPolicy), but an empty package
     * is a fact about the box rather than a decision about the catalogue.
     *
     * @return Collection<int, Panel>
     */
    public function testablePanelsFor(Tenant $tenant, BotUser $user): Collection
    {
        $source = OfferCode::source($tenant);
        [$allowed, , $hidden] = app(BuyScreen::class)->scopeFor($tenant, $user, forPurchase: false);
        $pinned = TrialPolicy::settings($source)['panels'];

        return $source->panels()
            ->where('status', 'active')
            ->withinSaleQuota()
            ->whereIn('audience', $allowed)
            ->when($pinned !== [], fn ($q) => $q->whereIn('id', $pinned))
            ->when($hidden, fn ($q) => $q->whereNotIn('id', $hidden))
            ->with(['locations'])
            // The owner's arrangement (PanelOrder) — the same order the buy menu draws.
            ->orderBy('sort_order')->orderBy('id')
            ->get()
            ->filter(fn (Panel $panel) => TrialPolicy::trialLocations($panel)->isNotEmpty())
            ->values();
    }

    /** Servers this customer has already tested (within the current window). @return list<int> */
    public function testedPanelIds(Tenant $source, BotUser $user): array
    {
        $window = TrialPolicy::settings($source)['window'];
        $ids = [];

        foreach (TrialPolicy::counted(TrialPolicy::history($source, $user), $window) as $entry) {
            if ($entry['panel_id'] !== null) {
                $ids[] = (int) $entry['panel_id'];
            }
        }

        return array_values(array_unique($ids));
    }
}
