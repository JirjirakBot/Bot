<?php

namespace App\Support;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What a subscription is CALLED on the panel: «ali_6788755» — a name the buyer chose, then their
 * Telegram id, unless the shop asked for another shape (see UsernameStyle).
 *
 * Every account used to be provisioned as `u{botUserId}o{orderId}`, which is unambiguous and tells
 * nobody anything. An admin looking at a panel full of those cannot say whose service any row is
 * without three lookups, and a customer with four configs cannot tell which is which at all — both
 * of which are questions asked daily.
 *
 * The two halves each do one job. The name is the customer's own word for the service, so THEY can
 * recognise it; the numeric Telegram id is a fingerprint nobody shares, so an admin can attribute a
 * row on sight and two customers who both call their service «ali» never collide.
 *
 * ── Why the collision suffix exists anyway ──────────────────────────────────────────────────
 *
 * The id makes the name unique per PERSON, not per service, and one person buying twice with the same
 * name would land on it twice. That is not a cosmetic clash: every adapter's createAccount() is
 * idempotent by username — it returns the EXISTING account rather than creating a second one — so a
 * duplicate name would silently point two of our rows at one panel account, and the second customer
 * order would be «provisioned» with the first one's traffic and expiry. Hence `unique()`, and hence
 * it asks the database rather than trusting the id.
 *
 * ── The panels' rules, which is where the limits come from ──────────────────────────────────
 *
 * Marzban and PasarGuard validate the username against `^\w{3,32}$`-shaped rules, so the output is
 * restricted to `[a-z0-9_]` and capped at 32 characters — a name typed in Persian therefore cannot be
 * used verbatim, which is why the buy step asks for latin letters and every caller has a fallback.
 * 3x-ui is looser (it is an `email` field there) and accepts the same strings happily.
 */
final class ServiceUsername
{
    /** Longest buyer-chosen part; the id and any collision suffix are appended after it. */
    public const MAX_BASE = 12;

    /** Marzban/PasarGuard refuse anything longer, so the whole username is capped here. */
    public const MAX_LENGTH = 32;

    /** …and anything shorter. A two-letter name passes slug(), so on its own it has to be lengthened. */
    public const MIN_LENGTH = 3;

    /** How many «_2 … _N» variants to try before falling back to a random tail. */
    private const MAX_TRIES = 50;

    /** What a name becomes when the buyer never chose one and nothing about them is usable. */
    public const FALLBACK = 'sub';

    /**
     * A typed name reduced to what a panel accepts, or null when nothing usable is left.
     *
     * Two characters is the floor rather than one, because a single letter is not a name anybody
     * means — and because it is what makes the fallbacks work: «عضو ۱» (an unnamed-member label)
     * reduces to «1», and treating that as the buyer's chosen name would put a service called `1_…`
     * on the panel instead of falling through to their Telegram handle.
     */
    public static function slug(?string $name): ?string
    {
        $slug = Num::normalize(mb_strtolower(trim((string) $name)));
        $slug = (string) preg_replace('/[^a-z0-9]+/', '_', $slug);
        $slug = trim((string) preg_replace('/_+/', '_', $slug), '_');
        // Trimmed AFTER the cut too: chopping «ali-reza-2» at the limit can leave a trailing «_».
        $slug = trim(substr($slug, 0, self::MAX_BASE), '_');

        return mb_strlen($slug) >= 2 ? $slug : null;
    }

    /**
     * The name part for an order: what the buyer chose, else the best thing we know about them.
     *
     * A trial, a claimed gift and a family child are never named by anybody, and they still have to
     * be attributable — so the Telegram handle, then the first name, then a constant. The constant is
     * reached only by an account with no name, no handle and no latin characters in either.
     */
    public static function baseFor(Order $order, ?BotUser $user = null): string
    {
        $user ??= $order->botUser;

        return self::slug($order->meta['custom_name'] ?? null)
            ?? self::slug($user?->username)
            ?? self::slug($user?->first_name)
            ?? self::FALLBACK;
    }

    /**
     * «ali» + 6788755 → «ali_6788755», or «ali_6788755_2» when that one is already on the panel.
     *
     * Scoped to the panel because that is where the name has to be unique: a shop's resellers sell
     * from the OWNER's panels, so two tenants' accounts can share one, and a tenant-scoped check
     * would hand both the same username. `$exceptOrderId` is the retry case — a provisioning job that
     * failed after writing its account row must recompute the SAME name, not step around itself.
     */
    public static function unique(
        string $base,
        int|string|null $telegramId,
        ?int $panelId = null,
        ?int $exceptOrderId = null,
    ): string {
        return self::uniqueFrom(
            self::slug($base) ?? self::FALLBACK,
            $telegramId ? '_'.$telegramId : '',
            $panelId,
            $exceptOrderId,
        );
    }

    /**
     * The name for an order under THIS SHOP's chosen style — the one provisioning actually calls.
     *
     * `unique()` above is the name_id shape hard-coded, and it stays because it is what two thirds of
     * the styles reduce to and what every existing caller means. This is the layer that reads the
     * setting: it decides the base and the tail, and hands both to the same collision loop, so a shop
     * changing its style changes what new services are called and nothing else about how they are
     * made unique.
     *
     * `$exceptOrderId` matters more here than it looks. Every style is a pure function of the order
     * and the buyer — deliberately, including the two that look random — so a retry after a partial
     * failure recomputes the same name and finds its OWN account row already holding it. Excluding
     * that row is what stops the retry from politely stepping around itself and provisioning a
     * second, orphaned account.
     */
    public static function forOrder(
        ?Tenant $tenant,
        Order $order,
        ?BotUser $user = null,
        ?int $panelId = null,
        ?int $exceptOrderId = null,
    ): string {
        $user ??= $order->botUser;
        $telegramTail = $user?->telegram_id ? '_'.$user->telegram_id : '';

        // The two styles whose tail is not a function of the order: generated once, kept on it.
        $style = UsernameStyle::of($tenant);
        if ($style === UsernameStyle::RANDOM) {
            return self::randomFor($tenant, $order, $panelId, $exceptOrderId);
        }
        if ($style === UsernameStyle::SEQUENTIAL) {
            return self::sequentialFor($tenant, $order, $panelId, $exceptOrderId);
        }

        [$base, $tail] = match ($style) {
            UsernameStyle::NAME_ONLY => [self::baseFor($order, $user), ''],
            UsernameStyle::PREFIX_ID => [UsernameStyle::prefix($tenant), $telegramTail],
            UsernameStyle::PREFIX_TOKEN => [UsernameStyle::prefix($tenant), '_'.self::token($order, 6)],
            UsernameStyle::TOKEN => [self::token($order, 8), ''],
            // Not slugged through MAX_BASE: «u1234567o890123» is longer than a name may be and is
            // still one atom — truncating it would drop the order id, which is the half that makes it
            // unique. It cannot exceed MAX_LENGTH for any real id, and fit() would catch it if it did.
            UsernameStyle::USER_ORDER => ['u'.($user?->id ?? 0).'o'.$order->id, ''],
            default => [self::baseFor($order, $user), $telegramTail],
        };

        return self::uniqueFrom($base, $tail, $panelId, $exceptOrderId);
    }

    /**
     * A token that looks random and is not: the same order always derives the same one.
     *
     * Str::random() here would be a bug with a long fuse — see the class docblock on retries, and
     * UsernameStyle's. The tenant id is in the hash so two shops provisioning their order #1 onto one
     * shared panel do not derive the same token and collide on every single sale.
     */
    public static function token(Order $order, int $length): string
    {
        return substr(hash('sha256', 'svcname:'.$order->tenant_id.':'.$order->id), 0, max(2, $length));
    }

    /**
     * «🎲 تصادفی» — the tail this order was given, or a new one when it has none or it is taken.
     *
     * The first tail is written to the order BEFORE the panel is asked, which is what makes a retry
     * safe: the job that failed after creating the account comes back, reads the same tail, and finds
     * its own row holding the name (excluded via `$exceptOrderId`) instead of provisioning a second,
     * orphaned account under a fresh random name. Only a collision with somebody ELSE rolls again —
     * and the new tail is written back just the same.
     */
    private static function randomFor(?Tenant $tenant, Order $order, ?int $panelId, ?int $exceptOrderId): string
    {
        $prefixed = UsernameStyle::randomPrefixed($tenant);
        $build = fn (string $tail): string => $prefixed ? self::fit(UsernameStyle::prefix($tenant), '_'.$tail) : $tail;
        $tail = is_string($order->meta['username_random'] ?? null) ? $order->meta['username_random'] : null;

        for ($i = 0; $i < self::MAX_TRIES; $i++) {
            if ($tail === null || $i > 0) {
                $tail = self::randomTail(UsernameStyle::randomLength($tenant));
                self::remember($order, 'username_random', $tail);
            }
            $candidate = $build($tail);
            if (! self::taken($candidate, $panelId, $exceptOrderId)) {
                return $candidate;
            }
        }

        return $build($tail.Str::lower(Str::random(3)));
    }

    /**
     * «🔢 ترتیبی» — this order's number, or the next one from the shop's counter.
     *
     * Kept on the order for the same reason as the random tail. A number that turns out to be taken
     * (a service imported by hand as «vpn_0042», say) is skipped for the next one rather than given a
     * «_2» suffix, so the panel keeps reading as a sequence.
     */
    private static function sequentialFor(?Tenant $tenant, Order $order, ?int $panelId, ?int $exceptOrderId): string
    {
        $source = UsernameStyle::settingsSource($tenant) ?? $order->tenant;
        $pad = UsernameStyle::padding($tenant);
        $prefix = UsernameStyle::prefix($tenant);
        $number = is_numeric($order->meta['username_seq'] ?? null) ? (int) $order->meta['username_seq'] : null;

        for ($i = 0; $i < self::MAX_TRIES; $i++) {
            if ($number === null || $i > 0) {
                $number = self::nextSequence($source);
                self::remember($order, 'username_seq', $number);
            }
            $candidate = self::fit($prefix, '_'.str_pad((string) $number, $pad, '0', STR_PAD_LEFT));
            if (! self::taken($candidate, $panelId, $exceptOrderId)) {
                return $candidate;
            }
        }

        return self::fit($prefix, '_'.$number.'_'.Str::lower(Str::random(4)));
    }

    /**
     * The next number from a shop's counter — given out once, whoever else is asking.
     *
     * Row-locked and incremented in one transaction: two orders provisioning at the same moment must
     * not both read 41 and both call themselves 42.
     */
    public static function nextSequence(?Tenant $tenant): int
    {
        if (! $tenant) {
            return random_int(1, 999_999);
        }

        return DB::transaction(function () use ($tenant): int {
            $locked = Tenant::whereKey($tenant->id)->lockForUpdate()->first(['id', 'username_seq']);
            $next = (int) ($locked?->username_seq ?? 0) + 1;
            Tenant::whereKey($tenant->id)->update(['username_seq' => $next]);
            $tenant->setAttribute('username_seq', $next);
            $tenant->syncOriginalAttribute('username_seq');

            return $next;
        });
    }

    /** Lower-case letters and numbers — what every panel accepts in a username. */
    public static function randomTail(int $length): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $tail = '';
        for ($i = 0; $i < $length; $i++) {
            $tail .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $tail;
    }

    /** Write one key onto the order's meta now, so a retry of this provisioning reads it back. */
    private static function remember(Order $order, string $key, string|int $value): void
    {
        $order->forceFill(['meta' => array_merge($order->meta ?? [], [$key => $value])]);
        if ($order->exists) {
            $order->save();
        }
    }

    /** The collision loop: base + tail, then «_2 … _N», then a random tail as the last resort. */
    private static function uniqueFrom(
        string $base,
        string $tail,
        ?int $panelId = null,
        ?int $exceptOrderId = null,
    ): string {
        $tail = self::tailFor($base, $tail);

        for ($i = 1; $i <= self::MAX_TRIES; $i++) {
            $suffix = $i === 1 ? '' : '_'.$i;
            $candidate = self::fit($base, $tail.$suffix);

            if (! self::taken($candidate, $panelId, $exceptOrderId)) {
                return $candidate;
            }
        }

        return self::fit($base, $tail.'_'.Str::lower(Str::random(5)));
    }

    /**
     * The name for a service being MOVED to another node — «ali_6788755_o412».
     *
     * A migration provisions a fresh account on the target and deletes the old one, so its name has
     * to be stable across job retries (or a retry orphans the account the first attempt made) AND
     * different from the account's current name (or, when the move is to another node on the SAME
     * panel, createAccount() idempotently hands back the very account the teardown then deletes —
     * losing the customer's service). The migrate order's id is the only thing that is both.
     *
     * `o` is what keeps it out of the way of `unique()`'s purely-numeric `_2` suffixes.
     */
    public static function forMigration(Account $account, Order $order): string
    {
        $tenant = $order->tenant;
        $style = UsernameStyle::of($tenant);
        $tgId = $account->botUser?->telegram_id;

        // The moved service keeps whatever identity this shop's style gives a service — a shop that
        // chose «فقط کد یکتا» must not have a customer's name appear on the panel the first time one
        // of their services is relocated.
        $base = match ($style) {
            UsernameStyle::NAME_ID, UsernameStyle::NAME_ONLY => self::slug($account->meta['label'] ?? null)
                ?? self::slug($account->botUser?->username)
                ?? self::slug($account->botUser?->first_name)
                ?? self::FALLBACK,
            UsernameStyle::TOKEN => self::token($order, 8),
            // «🎲» and «🔢» give a service its identity once, on the order that bought it: the moved
            // service keeps that tail or number — «vpn_0042» moves as «vpn_0042_o412», not as a
            // «vpn_o412» the customer and the seller no longer recognise. A service bought before the
            // style (nothing stored) keeps the old fallback.
            UsernameStyle::RANDOM => ($tail = self::storedOn($account, 'username_random')) !== null
                ? (UsernameStyle::randomPrefixed($tenant) ? self::fit(UsernameStyle::prefix($tenant), '_'.$tail) : $tail)
                : (UsernameStyle::randomPrefixed($tenant) ? UsernameStyle::prefix($tenant) : self::token($order, 8)),
            UsernameStyle::SEQUENTIAL => ($number = self::storedOn($account, 'username_seq')) !== null && is_numeric($number)
                ? self::fit(UsernameStyle::prefix($tenant), '_'.str_pad((string) (int) $number, UsernameStyle::padding($tenant), '0', STR_PAD_LEFT))
                : UsernameStyle::prefix($tenant),
            UsernameStyle::USER_ORDER => 'u'.($account->bot_user_id ?? 0),
            default => UsernameStyle::prefix($tenant),
        };

        // Only the styles that publish the Telegram id keep publishing it here.
        $idTail = in_array($style, [UsernameStyle::NAME_ID, UsernameStyle::PREFIX_ID], true) && $tgId
            ? '_'.$tgId
            : '';

        return self::fit($base, $idTail.'_o'.$order->id);
    }

    /** A naming value the service's own purchase order kept (username_random / username_seq), or null. */
    private static function storedOn(Account $account, string $key): ?string
    {
        $value = $account->order?->meta[$key] ?? null;

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    /**
     * What the buyer is told their service will be called, for the naming step's prompt.
     *
     * Only the two name-carrying styles ever reach this — the step is skipped under the others — so it
     * answers one question: is the Telegram id appended or not. Showing «ali_6788755» to a shop that
     * chose «فقط نام مشتری» would be promising something the panel will not say.
     */
    public static function preview(?Tenant $tenant, ?BotUser $user, string $name): string
    {
        if (UsernameStyle::of($tenant) === UsernameStyle::NAME_ONLY) {
            return $name.self::tailFor($name, '');
        }

        return $name.($user?->telegram_id ? '_'.$user->telegram_id : '');
    }

    /**
     * The tail, or «_1» when name+tail is too short for a panel to take: «al» → «al_1».
     *
     * Only «فقط نام مشتری» gets here, since every other style carries an id or a token. A constant,
     * not a random tail, so a retry of the same order still asks for the same name.
     */
    private static function tailFor(string $base, string $tail): string
    {
        return strlen($base.$tail) < self::MIN_LENGTH ? $tail.'_1' : $tail;
    }

    /** Keep name+tail inside the panels' 32-character ceiling by shortening the NAME, never the id. */
    private static function fit(string $base, string $tail): string
    {
        $room = max(1, self::MAX_LENGTH - strlen($tail));

        return trim(substr($base, 0, $room), '_').$tail;
    }

    /** Is this username already on the panel (any tenant — resellers share the owner's panels)? */
    private static function taken(string $candidate, ?int $panelId, ?int $exceptOrderId): bool
    {
        return Account::query()
            ->where('external_id', $candidate)
            ->when($panelId !== null, fn ($q) => $q->where('panel_id', $panelId))
            ->when($exceptOrderId !== null, fn ($q) => $q->where('order_id', '!=', $exceptOrderId))
            ->exists();
    }
}
