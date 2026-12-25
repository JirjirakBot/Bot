<?php

namespace App\Support;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * The bank cards a shop collects card-to-card payments on — reading them, and repairing the old shape.
 *
 * A shop used to have exactly one card, stored as `payment_config.card.number`. It now has a list,
 * and this is the single place that knows both shapes, because the migration has to happen wherever a
 * card is first READ rather than at deploy time: the settings screen, the checkout that prints one to
 * the customer, and the matcher that reconciles a deposit all reach for the list, and any of them can
 * be the first to do so after an upgrade.
 *
 * Not a screen method, though it started as one. It writes to the tenant and returns data; it draws
 * nothing, and a checkout has no business resolving a BotContext to ask which cards exist.
 */
final class BankCards
{
    /**
     * How many cards one shop may hold.
     *
     * The admin list writes every card into ONE message (4096 characters) with one button each, and
     * past a few dozen it stops fitting — Telegram refuses the edit and the seller is left on a
     * screen that no longer opens, with no way to reach the cards to delete one. Fifty is far beyond
     * any rotation a shop runs and still renders with room to spare.
     */
    public const MAX = 50;

    /**
     * «🏪 بخش» — the sides of the shop a card can be kept for. A card with none is «همه بخش‌ها».
     *
     * `vpn` and `product` are OrderKind's two. A shop that sells both may want their deposits in
     * different accounts: «شماره کارت‌های متفاوت برای محصولات دیجیتال و VPN».
     */
    public const SECTIONS = [
        'vpn' => 'سرویس‌های VPN',
        'product' => 'سرویس‌های آماده',
    ];

    /**
     * The tenant's card list, migrating a legacy single card into it exactly once.
     *
     * The migration used to live inline in adminPayCard() and left `card.number` in place after
     * copying it — which made DELETE LOOK BROKEN. Tapping 🗑 on the only card emptied `cards`, the
     * screen re-rendered, the migration saw an empty list with `card.number` still set, and put the
     * very same card straight back. The admin taps delete, gets "کارت حذف شد", and the card is still
     * there. Consuming the legacy key is what makes the deletion stick.
     *
     * @return list<array{number: string, holder?: string, group_id?: int|null, active?: bool, panel_id?: int, panel_ids?: list<int>}>
     */
    public static function of(Tenant $tenant): array
    {
        $pc = $tenant->payment_config ?? [];
        if (isset($pc['card']) && ! is_array($pc['card'])) {
            $pc['card'] = [];
        }
        $cards = self::wellFormed($pc['card']['cards'] ?? []);

        if ($cards === [] && ! empty($pc['card']['number'])) {
            $cards = [[
                'number' => $pc['card']['number'],
                'holder' => $pc['card']['holder'] ?? 'صاحب حساب',
            ]];
        }

        // Always drop the legacy keys, whether we just migrated them or a previous half-migration
        // left them behind — while `card.number` exists it can resurrect a deleted card.
        if (isset($pc['card']['number']) || isset($pc['card']['holder'])) {
            unset($pc['card']['number'], $pc['card']['holder']);
            $pc['card']['cards'] = $cards;
            $tenant->update(['payment_config' => $pc]);
            $tenant->refresh();
        }

        return $cards;
    }

    /**
     * The cards THIS buyer may be shown — their group's own, else the shop's general ones.
     *
     * «کارت بانکی مجزا برای هر گروه کاربری». A shop with a wholesale group can route its deposits to
     * a different account, and the rule is deliberately «most specific wins, entirely»: if the buyer's
     * group has cards of its own, ONLY those are offered. Mixing them with the general list would send
     * some of that group's deposits to the wrong account at random, which is worse than either choice.
     *
     * The fallback matters as much as the feature: a group with no cards of its own is not a group
     * that cannot pay. It gets the general list — the cards with no group on them — and a shop that
     * has assigned every card to some group still gets the whole list rather than an invoice with no
     * card number on it.
     *
     * Only ACTIVE cards are ever offered. A card the seller paused («⏸ غیرفعال») stays in the list —
     * its holder, group and history intact — but is invisible here, so the group fallback below is
     * decided among the cards a customer may actually pay into: a group whose own card is paused for
     * the day pays into the general list rather than into a blocked account.
     *
     * ── And for what ────────────────────────────────────────────────────────────────────────────
     *
     * «🏪 بخش» is a FENCE, not a preference: a card kept for some sections is never shown for a sale
     * of another one, even when that card is the only one of the sale's server. So the section is asked first, and a sale whose section has neither a
     * card of its own nor an open one gets NO card: card-to-card is not offered for it
     * (PaymentKeyboard), and the card screens tell the seller which sections those are.
     *
     * A plain wallet charge (`$section` null) belongs to no section, so there is nothing to fence it
     * by: the open cards, else the VPN ones — what a wallet is mostly spent on — and only then a card
     * of another section. It never ends with no card while the shop has one.
     *
     * A group's own cards are asked first, whole; the general ones answer when none of them may take
     * this payment.
     *
     * @return list<array{number: string, holder?: string, group_id?: int|null, sections?: list<string>, active?: bool, panel_id?: int, panel_ids?: list<int>}>
     */
    public static function forBuyer(Tenant $tenant, ?BotUser $buyer, ?string $section = null, ?int $panelId = null): array
    {
        $cards = self::active($tenant);
        $groupId = $buyer?->group_id;

        $own = $groupId
            ? array_values(array_filter($cards, fn (array $c) => (int) ($c['group_id'] ?? 0) === (int) $groupId))
            : [];
        $general = array_values(array_filter($cards, fn (array $c) => empty($c['group_id'])));
        $pools = [$own, $general !== [] ? $general : $cards];

        foreach ($pools as $pool) {
            foreach ($section !== null ? [$section] : [null, ...array_keys(self::SECTIONS)] as $for) {
                if (($fit = self::fitting($pool, $for, $panelId)) !== []) {
                    return $fit;
                }
            }
        }

        return [];
    }

    /** The cards this order may be paid into — what its invoice picks from, and whether it can have one. */
    public static function forOrder(Tenant $tenant, ?Order $order): array
    {
        return self::forBuyer($tenant, $order?->botUser, self::sectionOf($order), self::panelOf($order));
    }

    /**
     * Of these cards, the ones that may take a payment of this section, on this panel.
     *
     * «🖥 پنل» narrows what the section left: partners who each run a server and each collect for it.
     * The cards kept for the panel being paid for come first, then the ones kept for no panel; a card
     * kept for ANOTHER panel answers only when there is nothing else (the card screens warn of that).
     *
     * @param  list<array<string,mixed>>  $pool
     * @return list<array<string,mixed>>
     */
    private static function fitting(array $pool, ?string $section, ?int $panelId): array
    {
        $kept = array_values(array_filter($pool, fn (array $c) => $section !== null && in_array($section, self::sections($c), true)));
        $open = array_values(array_filter($pool, fn (array $c) => self::sections($c) === []));
        $onPanel = fn (array $cards): array => array_values(array_filter($cards, fn (array $c) => $panelId !== null && in_array($panelId, self::panelIds($c), true)));
        $noPanel = fn (array $cards): array => array_values(array_filter($cards, fn (array $c) => self::panelIds($c) === []));

        $order = match ($section) {
            // Nothing in the store is on a panel: a card kept for the section takes it whatever panels it
            // also names. A partner's card, kept for a server only, comes last.
            'product' => [$kept, $noPanel($open), $open],
            default => [$onPanel($kept), $onPanel($open), $noPanel($kept), $noPanel($open), $kept, $open],
        };

        foreach ($order as $cards) {
            if ($cards !== []) {
                return $cards;
            }
        }

        return [];
    }

    /**
     * The sections a card is kept for. An empty list means «همه بخش‌ها».
     *
     * Cards saved before a card could have several carry one `section`. Read through here rather than
     * off the key: the list is JSON on the tenant row, and a section this code does not know — a hand
     * edit, a restore from a newer release — must read as «none», not as a fence nothing can match.
     *
     * @return list<string>
     */
    public static function sections(array $card): array
    {
        $stored = is_array($card['sections'] ?? null) ? $card['sections'] : [$card['section'] ?? null];

        return array_values(array_filter(array_keys(self::SECTIONS), fn (string $s) => in_array($s, $stored, true)));
    }

    /**
     * Keep the card for these sections. None and all of them are the same thing: «همه بخش‌ها».
     *
     * @param  list<string>  $sections
     */
    public static function withSections(array $card, array $sections): array
    {
        unset($card['section'], $card['sections']);
        $sections = array_values(array_intersect(array_keys(self::SECTIONS), $sections));

        return $sections === [] || count($sections) === count(self::SECTIONS) ? $card : $card + ['sections' => $sections];
    }

    /**
     * The sections this shop sells and no active card may take — card-to-card is not offered there.
     *
     * Only what the shop really sells is named: a shop with no ready products has nothing to fix.
     *
     * @return list<string>
     */
    public static function sectionsWithoutCard(Tenant $tenant): array
    {
        $active = self::active($tenant);
        if ($active === [] || array_filter($active, fn (array $c) => self::sections($c) === [] && empty($c['group_id'])) !== []) {
            return [];
        }
        $sells = [
            'vpn' => fn (): bool => Plan::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('is_active', true)->where('is_manual', false)->exists(),
            'product' => fn (): bool => Plan::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('is_active', true)->where('is_manual', true)->exists(),
        ];

        return array_values(array_filter(
            array_keys(self::SECTIONS),
            fn (string $s) => self::forBuyer($tenant, null, $s) === [] && $sells[$s](),
        ));
    }

    /**
     * Sections are in use, and no active card is left for «همه بخش‌ها» — a plain wallet charge then
     * lands on a card set aside for something. The card screens say so (PayCardScreen).
     */
    public static function sectionsLeaveNoOpenCard(Tenant $tenant): bool
    {
        $active = self::active($tenant);

        return $active !== [] && array_filter($active, fn (array $c) => self::sections($c) === []) === [];
    }

    /**
     * The panels a card is kept for. An empty list means «همه پنل‌ها».
     *
     * Older cards store one panel_id. Keep deleted panel IDs until the admin removes them so that
     * deleting a panel cannot silently turn its cards into general-purpose cards.
     *
     * @return list<int>
     */
    public static function panelIds(array $card): array
    {
        $stored = is_array($card['panel_ids'] ?? null) ? $card['panel_ids'] : [$card['panel_id'] ?? null];
        $ids = [];
        foreach ($stored as $value) {
            if (! is_int($value) && ! is_string($value)) {
                continue;
            }
            $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id !== false) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    /**
     * Panels are in use, and no active card is left for «همه پنل‌ها».
     *
     * The digital store and the wallet charge of a customer with no service then
     * land on a partner's card at random — forBuyer() never leaves an invoice without a card. Not an
     * error, but not what partners splitting their money meant either, so the card screens say so.
     */
    public static function panelsLeaveNoOpenCard(Tenant $tenant): bool
    {
        $active = self::active($tenant);
        $fenced = array_filter($active, fn (array $c) => self::panelIds($c) !== []);

        return $fenced !== [] && count($fenced) === count($active);
    }

    /** Does any active card of this shop collect for specific panels? */
    public static function usesPanels(Tenant $tenant): bool
    {
        foreach (self::active($tenant) as $card) {
            if (self::panelIds($card) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Which panel this order's card payment belongs to, or null when it belongs to none.
     *
     * A sale or a renewal answers for itself (Order::panelId). A wallet top-up made to settle an
     * invoice («🧩 پرداخت ترکیبی») belongs to that invoice. A wallet charge made for its own sake is
     * spent later on whatever the customer buys, and what they buy is overwhelmingly the renewal of the
     * service they already have — so it goes to the panel of their latest service, a live one first.
     * A customer with no service has no panel: the «همه پنل‌ها» cards take it.
     *
     * Asked only of a shop that keeps a card for some panel, so every other shop pays no query here.
     */
    public static function panelOf(?Order $order): ?int
    {
        if ($order === null || ! $order->tenant || ! self::usesPanels($order->tenant)) {
            return null;
        }
        if (! ($order->meta['wallet_topup'] ?? false)) {
            return $order->panelId();
        }

        $forId = (int) ($order->meta['then_pay_order'] ?? 0);
        if ($forId > 0) {
            $for = Order::withoutGlobalScopes()
                ->where('tenant_id', $order->tenant_id)
                ->where('bot_user_id', $order->bot_user_id)
                ->whereKey($forId)
                ->first();

            return $for?->panelId();
        }

        $panelId = Account::withoutGlobalScopes()
            ->where('tenant_id', $order->tenant_id)
            ->where('bot_user_id', $order->bot_user_id)
            ->whereNotNull('panel_id')
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->value('panel_id');

        return $panelId !== null ? (int) $panelId : null;
    }

    /** «همه بخش‌ها» or «سرویس‌های VPN، سرویس‌های آماده» — what a card collects for. */
    public static function sectionLabel(array $card): string
    {
        $sections = self::sections($card);

        return $sections === [] ? 'همه بخش‌ها' : implode('، ', array_map(fn (string $s) => self::SECTIONS[$s], $sections));
    }

    /**
     * Which section this order's card payment belongs to, or null when it belongs to none.
     *
     * A sale answers for itself (OrderKind). A wallet top-up is asked what it was drawn FOR, because
     * that is the money the seller is sorting: the shortfall of a «🧩 پرداخت ترکیبی» is the section of the invoice it completes. A wallet
     * charge made for its own sake is for nothing in particular.
     */
    public static function sectionOf(?Order $order): ?string
    {
        if ($order === null) {
            return null;
        }
        if ($order->meta['wallet_topup'] ?? false) {
            // `then_pay_order` is how a hybrid top-up names the invoice it settles (BuyScreen::
            // hybridTopUp). Read within the same shop and buyer, so a crafted or stale id can only
            // ever resolve to one of this customer's own orders.
            $forId = (int) ($order->meta['then_pay_order'] ?? 0);
            $for = $forId > 0
                ? Order::withoutGlobalScopes()
                    ->where('tenant_id', $order->tenant_id)
                    ->where('bot_user_id', $order->bot_user_id)
                    ->whereKey($forId)
                    ->first()
                : null;

            return $for !== null ? OrderKind::of($for) : null;
        }

        return OrderKind::of($order);
    }

    /**
     * One of the cards this order may be paid into, at random — the rotation that spreads volume
     * across accounts.
     *
     * Null when no active card may take it (none added, every one paused, or all kept for other
     * sections); the card rail is then not offered (PaymentKeyboard::cardReady), so this is reached
     * only by a caller that skipped that check.
     */
    public static function pickFor(Tenant $tenant, ?Order $order): ?array
    {
        $cards = self::forOrder($tenant, $order);

        return $cards === [] ? null : $cards[array_rand($cards)];
    }

    /**
     * Is this card offered to customers?
     *
     * The flag is stored only when a card is paused (`active: false`); a card without the key — every
     * card saved before pausing existed — is active. So the default needs no migration and an
     * untouched shop behaves exactly as it did.
     */
    public static function isActive(array $card): bool
    {
        $flag = $card['active'] ?? null;
        if ($flag === null || is_bool($flag)) {
            return $flag !== false;
        }

        // Anything else was not written by this code — a hand-edited row, a restore, a JSON tool that
        // stringified the flag. `"false"` and `"0"` are truthy to PHP, and reading a paused card as
        // active is the dangerous direction: it puts a blocked account back on customers' invoices.
        // So a recognisable «off» spelling pauses it; only something unrecognisable falls back to
        // the absent-key default.
        return filter_var($flag, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
    }

    /**
     * The cards a customer may be shown at all: numbered, and not paused by the seller.
     *
     * The single customer-facing reader. The admin list reads of() and shows every card, paused ones
     * included, because a paused card is one the seller means to bring back. What this deliberately
     * does NOT govern is a payment already issued: its card is copied into the payment's payload at
     * invoice time, so pausing a card later never strands a receipt that is on its way — approval,
     * and the receipt notice all read the payload, not this list.
     *
     * @return list<array{number: string, holder?: string, group_id?: int|null, active?: bool, panel_id?: int, panel_ids?: list<int>}>
     */
    public static function active(Tenant $tenant): array
    {
        return array_values(array_filter(
            self::of($tenant),
            fn (array $c) => ! empty($c['number']) && self::isActive($c),
        ));
    }

    /**
     * The card at this list position — but only if it is still the card the admin was looking at.
     *
     * Cards are addressed by position, and positions shift when a card is deleted. A button drawn
     * before somebody else deleted card ۱ would otherwise pause or delete whichever card slid into
     * its slot. So the per-card buttons carry a reference (ref()) that fingerprints the card itself,
     * and a reference that no longer matches the card at that position resolves to nothing — the
     * screen then says the list changed instead of acting on the wrong account.
     *
     * The fingerprint is the last four digits AND a check over the whole number and the holder. Last
     * four alone was not enough: two cards of the same bank routinely share them, and after a delete
     * the card that slid into the slot could carry the very same four digits — the button then acted
     * on the wrong account, which is precisely what the reference exists to prevent.
     *
     * A bare index is what buttons drawn before references existed carry. It is honoured only where
     * `$bareIndex` says so — the screens that SHOW a card before anything is done to it — and never by
     * an action that changes one, because a bare index cannot tell a stale button from a fresh one.
     *
     * @return array{0: int, 1: array<string,mixed>}|null [index, card]
     */
    public static function resolve(Tenant $tenant, string $ref, bool $bareIndex = false): ?array
    {
        if (preg_match('/^\d{1,4}$/', $ref) === 1) {
            if (! $bareIndex) {
                return null;
            }
            $index = (int) $ref;
            $card = self::of($tenant)[$index] ?? null;

            return is_array($card) ? [$index, $card] : null;
        }
        if (preg_match('/^(\d{1,4})-\d{8}$/', $ref, $m) !== 1) {
            return null;
        }
        $index = (int) $m[1];
        $card = self::of($tenant)[$index] ?? null;
        if (! is_array($card) || ! hash_equals(self::ref($index, $card), $ref)) {
            return null;
        }

        return [$index, $card];
    }

    /**
     * The reference a per-card button carries: `{index}-{last four}{check}` — see resolve().
     *
     * Digits only, eight after the dash, so it fits callback data with room to spare and the cancel
     * router can recognise it without knowing anything about cards.
     */
    public static function ref(int $index, array $card): string
    {
        $digits = self::digits($card);
        $check = crc32($digits.'|'.trim((string) ($card['holder'] ?? ''))) % 10000;

        return $index.'-'.str_pad(self::tail($card), 4, '0', STR_PAD_LEFT).str_pad((string) $check, 4, '0', STR_PAD_LEFT);
    }

    /** The last four digits of a card number. */
    public static function tail(array $card): string
    {
        return substr(self::digits($card), -4);
    }

    /** The card number as bare ASCII digits — a stored number may carry dashes or Persian digits. */
    private static function digits(array $card): string
    {
        return (string) preg_replace('/\D+/', '', Num::normalize((string) ($card['number'] ?? '')));
    }

    /**
     * The entries of a stored card list that are cards at all.
     *
     * The list is JSON on the tenant row, so nothing but this code stops it holding a stray string,
     * a null, or an entry with no number (a hand edit, a restore, an importer that half-wrote one).
     * Every reader then reached `$card['number']` on it — a type error on the admin screen and at
     * the checkout. Such an entry is not a card a customer could pay into, so it is left out here,
     * once, and the next save writes the list back without it.
     *
     * @return list<array<string,mixed>>
     */
    private static function wellFormed(mixed $cards): array
    {
        if (! is_array($cards)) {
            return [];
        }

        return array_values(array_filter(
            $cards,
            fn ($c) => is_array($c) && is_scalar($c['number'] ?? null) && trim((string) $c['number']) !== '',
        ));
    }

    /**
     * «6037 9911 2233 4455» — the number in the four-digit groups printed on the card itself.
     *
     * Grouped because sixteen run-together digits are unreadable at a glance, and the admin list
     * exists precisely so a seller can tell their cards apart without opening each one. LTR-isolated
     * (U+2066…U+2069) so the groups do not reverse order inside a right-to-left Persian line.
     */
    public static function format(string $number): string
    {
        $digits = preg_replace('/\D+/', '', Num::normalize($number));

        return "\u{2066}".trim(chunk_split($digits, 4, ' '))."\u{2069}";
    }

    /**
     * Change the list under a row lock on the tenant, reading it fresh inside the lock.
     *
     * The list is one JSON column, so every edit is read-modify-write — and two admins editing at
     * once used to be last-writer-wins on the WHOLE list. One pauses card ۲ while the other adds a
     * card: whichever request saved second wrote back the list it had read, and the pause (or the
     * new card) silently vanished. A lost pause is the expensive one — the admin was told the
     * blocked card is off, and customers keep being sent to it.
     *
     * `$change` receives the fresh list by reference and returns whatever the caller needs back; the
     * list is written only if the callback changed it. Anything the callback decides (does this ref
     * still name a card, is this the last active one) is decided on the locked copy.
     *
     * @template T
     *
     * @param  callable(list<array<string,mixed>>): T  $change  takes the list BY REFERENCE
     * @return T
     */
    public static function change(Tenant $tenant, callable $change): mixed
    {
        return DB::transaction(function () use ($tenant, $change) {
            Tenant::query()->whereKey($tenant->getKey())->lockForUpdate()->first();
            $tenant->refresh();
            $cards = self::of($tenant);
            $before = $cards;
            $result = $change($cards);
            if ($cards !== $before) {
                self::save($tenant, $cards);
            }

            return $result;
        });
    }

    /** Write the list back, in one place, so the shape stays the shape `of()` reads. */
    public static function save(Tenant $tenant, array $cards): void
    {
        $pc = $tenant->payment_config ?? [];
        $pc['card']['cards'] = array_values($cards);
        $tenant->update(['payment_config' => $pc]);
        $tenant->refresh();
    }
}
