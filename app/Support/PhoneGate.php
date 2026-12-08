<?php

namespace App\Support;

use App\Bot\Kernel\Guards;
use App\Models\BotUser;
use App\Models\Tenant;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\KeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardMarkup;

/**
 * «📱 احراز شماره» — which parts of the shop ask a customer for a phone number first.
 *
 * ── Storage ────────────────────────────────────────────────────────────────────────────────
 *
 * The shop switch `require_phone` stays the MASTER: off, nothing asks. The chosen sections live on
 * `branding['phone_gate']` (a list of SECTIONS keys). A shop that turned `require_phone` on before
 * this existed has no such list and is read as LEGACY — exactly the sections the old single switch
 * covered (buying, free tests, the store, panel seats) — so nothing changes for it until an admin
 * opens the page and saves. Nothing is migrated, so there is nothing to lose.
 *
 * Saving keeps the master in step (any section → on, none → off), so the feature switchboard row and
 * the Filament form keep showing the truth.
 *
 * ── «all» ──────────────────────────────────────────────────────────────────────────────────
 *
 * The whole bot and the mini app are locked until the number is shared. It rides on OnboardingGate
 * (pending['phone']), so the main menu, every `/start` payload, requireEntry() screens and the
 * resume-after-gate machinery treat it exactly like the rules and the channels; BotHandlers' global
 * middleware stops every other customer update. A `/start` payload is processed (the referral is
 * recorded) BEFORE the gate asks, and replayed once the number arrives.
 * Support is NOT exempt: a locked customer who cannot share a number is told what to do, not given a
 * side door. Admins are never locked.
 *
 * Reseller bots keep their own settings: each tenant reads its own switch and list, as `require_phone`
 * always did.
 */
final class PhoneGate
{
    public const KEY = 'phone_gate';

    public const MASTER = 'require_phone';

    public const ALL = 'all';

    /** Marker on `bot_users.meta`: when this customer first hit the gate without a number. */
    public const BLOCKED_META = 'phone_blocked_at';

    /** @var array<string, string> key → label shown on the admin page */
    public const SECTIONS = [
        'buy' => '🛒 خرید سرویس جدید',
        'renew' => '🔄 تمدید سرویس',
        'trial' => '🎁 تست رایگان',
        'topup' => '💳 شارژ کیف پول',
        'reseller' => '🤝 درخواست نمایندگی',
        'store' => '🛍 سرویس‌های آماده',
        'seats' => '🧑‍💼 خرید پنل نمایندگی',
        self::ALL => '🔒 کل ربات و مینی‌اپ',
    ];

    /** What the single `require_phone` switch covered before sections existed. */
    public const LEGACY = ['buy', 'trial', 'store', 'seats'];

    /** @return list<string> the sections in force (empty while the master switch is off) */
    public static function sections(Tenant $tenant): array
    {
        if (! $tenant->switch(self::MASTER, false)) {
            return [];
        }

        $stored = ($tenant->branding ?? [])[self::KEY] ?? null;
        $list = is_array($stored) ? $stored : self::LEGACY;

        return array_values(array_intersect(array_keys(self::SECTIONS), array_map('strval', $list)));
    }

    public static function required(Tenant $tenant, string $section): bool
    {
        $sections = self::sections($tenant);

        return $sections !== [] && (in_array(self::ALL, $sections, true) || in_array($section, $sections, true));
    }

    /** Is the whole bot locked behind the number? */
    public static function locked(Tenant $tenant): bool
    {
        return in_array(self::ALL, self::sections($tenant), true);
    }

    public static function verified(BotUser $user): bool
    {
        return trim((string) $user->phone) !== '';
    }

    private static function exempt(Tenant $tenant, BotUser $user): bool
    {
        return app(Guards::class)->isAdmin($tenant, (int) $user->telegram_id);
    }

    /** Must THIS customer still share a number for the whole bot? (The «all» lock.) */
    public static function lockedFor(Tenant $tenant, BotUser $user): bool
    {
        return self::locked($tenant) && ! self::verified($user) && ! self::exempt($tenant, $user);
    }

    /**
     * Must this customer still share a number for `$section`?
     *
     * Admins are NOT exempt here: a section gate has always applied to the owner trying the shop out as
     * a customer (a free test, a purchase), and a test pins that. Only the whole-bot lock exempts
     * admins — it would shut them out of their own panel.
     */
    public static function owedFor(Tenant $tenant, BotUser $user, string $section): bool
    {
        return self::required($tenant, $section) && ! self::verified($user);
    }

    /**
     * Stop here unless this customer has shared their number — asking for it when not.
     *
     * Called at a section's entry AND at its action: an old button must not walk past it.
     */
    public static function passes(Nutgram $bot, Tenant $tenant, BotUser $user, string $section): bool
    {
        if (! self::owedFor($tenant, $user, $section)) {
            return true;
        }

        self::markBlockedUser($user);
        // Where to go once the number is in. A tap is replayed; a typed message has nothing to replay.
        $data = $bot->isCallbackQuery() ? (string) ($bot->callbackQuery()?->data ?? '') : '';
        if ($data !== '' && ! str_starts_with($data, 'gateok:')) {
            OnboardingGate::remember($user, OnboardingGate::BUY, ['tap' => $data]);
        }
        self::ask($bot, $tenant);

        return false;
    }

    /** The contact-request keyboard — Telegram attaches the account's own number, nobody types it. */
    public static function ask(Nutgram $bot, ?Tenant $tenant = null): void
    {
        $text = $tenant ? BotText::get($tenant, 'phone_request') : 'برای ادامه، لطفاً شماره تلفن خود را با دکمهٔ زیر تأیید کنید:';
        $bot->sendMessage(
            text: $text,
            reply_markup: ReplyKeyboardMarkup::make(resize_keyboard: true, one_time_keyboard: true)
                ->addRow(KeyboardButton::make('📱 اشتراک‌گذاری شماره من', request_contact: true)),
        );

        // A callback left unanswered spins on the customer's screen until Telegram times it out.
        if ($bot->isCallbackQuery()) {
            $bot->answerCallbackQuery();
        }
    }

    public static function markBlockedUser(BotUser $user): void
    {
        $meta = $user->meta ?? [];
        if (! isset($meta[self::BLOCKED_META])) {
            $user->forceFill(['meta' => array_merge($meta, [self::BLOCKED_META => now()->timestamp])])->save();
        }
    }

    /** The number was shared: store it, stamp when, and forget that the customer was waiting. */
    public static function record(BotUser $user, string $phone): void
    {
        $meta = $user->meta ?? [];
        unset($meta[self::BLOCKED_META]);
        $user->forceFill([
            'phone' => $phone,
            'phone_verified_at' => now(),
            'meta' => $meta,
        ])->save();
    }

    /**
     * Save the admin's choice. The master switch follows: any section on → on, none → off.
     *
     * @param  list<string>  $sections
     */
    public static function save(Tenant $tenant, array $sections): void
    {
        $sections = array_values(array_intersect(array_keys(self::SECTIONS), $sections));
        $branding = $tenant->branding ?? [];
        $branding[self::KEY] = $sections;
        $switches = $tenant->switches ?? [];
        $switches[self::MASTER] = $sections !== [];
        $tenant->update(['branding' => $branding, 'switches' => $switches]);
    }

    public static function toggle(Tenant $tenant, string $section): void
    {
        if (! array_key_exists($section, self::SECTIONS)) {
            return;
        }
        $now = self::sections($tenant);
        $next = in_array($section, $now, true) ? array_values(array_diff($now, [$section])) : [...$now, $section];
        self::save($tenant, $next);
    }

    /** @return array{total: int, verified: int, week: int, month: int, blocked: int} */
    public static function stats(Tenant $tenant): array
    {
        $users = fn () => BotUser::where('tenant_id', $tenant->id);
        $withPhone = fn () => $users()->whereNotNull('phone')->where('phone', '!=', '');

        return [
            'total' => $users()->count(),
            'verified' => $withPhone()->count(),
            'week' => $users()->where('phone_verified_at', '>=', now()->subDays(7))->count(),
            'month' => $users()->where('phone_verified_at', '>=', now()->subDays(30))->count(),
            'blocked' => $users()->where(fn ($q) => $q->whereNull('phone')->orWhere('phone', ''))
                ->whereNotNull('meta->'.self::BLOCKED_META)->count(),
        ];
    }

    /** What the mini app shows a locked customer. */
    public static function miniAppPayload(Tenant $tenant): array
    {
        $username = preg_replace('/[^A-Za-z0-9_]/', '', (string) $tenant->bot_username);

        return [
            'message' => 'برای استفاده از مینی‌اپ، ابتدا در ربات شمارهٔ خود را تأیید کنید.',
            'url' => $username !== '' ? "https://t.me/{$username}?start=phone" : null,
        ];
    }
}
