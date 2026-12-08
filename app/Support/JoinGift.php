<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\JoinGiftClaim;
use App\Models\Tenant;
use App\Services\WalletService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * «🎁 هدیه عضویت» — something every customer may take once, for having joined the shop.
 *
 * Different from the referral welcome (ReferralGift), which rewards being INVITED and is paid
 * silently at /start: this one is offered to a new member right after /start and stays in «👤 حساب
 * کاربری» until it is taken, for everyone, and is claimed by tapping «🎁 دریافت هدیه عضویت» — so it
 * passes the same onboarding gate a purchase does (rules, channels), which is what makes it worth a
 * seller's money: the gift is the reason to join the channel.
 *
 * The wallet is one balance in this edition, so a credit gift is plain wallet money — spendable on
 * anything, exactly like a top-up; a shop with no gateway at all (wallet only) can give it too.
 *
 * Three kinds, reusing what exists: wallet credit (WalletService, like a lottery win), or a one-use
 * discount code minted by OfferCode — the same machinery ReferralGift and the prize wheel use, so the
 * code lands in the shop's discount list with an expiry and a per-customer cap.
 *
 * ── Once, and only once ─────────────────────────────────────────────────────────────────────
 *
 * The claim runs in one transaction with the customer's row locked, re-checks inside the lock, and
 * writes a `join_gift_claims` row whose UNIQUE (tenant_id, bot_user_id) is the final word — a
 * double-tap or a redelivered update can reach the insert twice and still pay once.
 *
 * Config lives on the shop's own `branding['join_gift']` and the screen is owner-only: a reseller's
 * bot giving away wallet credit would be giving away its parent's margin.
 */
final class JoinGift
{
    public const KEY = 'join_gift';

    public const CREDIT = 'credit';

    public const PERCENT = 'percent';

    public const FIXED = 'fixed';

    /** type => what the seller reads on the picker. */
    public const TYPES = [
        self::CREDIT => '💰 اعتبار کیف پول',
        self::PERCENT => '٪ کد تخفیف درصدی',
        self::FIXED => '🎟 کد تخفیف مبلغ ثابت',
    ];

    public const DEFAULT_DAYS = 30;

    private const PREFIX = 'JOIN';

    /** @return array{enabled: bool, type: string, amount: int, days: int, new_only: bool, enabled_at: ?string} */
    public static function config(Tenant $tenant): array
    {
        $raw = (array) (($tenant->branding ?? [])[self::KEY] ?? []);
        $type = (string) ($raw['type'] ?? self::CREDIT);

        return [
            'enabled' => (bool) ($raw['enabled'] ?? false),
            'type' => isset(self::TYPES[$type]) ? $type : self::CREDIT,
            'amount' => max(0, (int) ($raw['amount'] ?? 0)),
            'days' => max(1, min(365, (int) ($raw['days'] ?? self::DEFAULT_DAYS))),
            'new_only' => (bool) ($raw['new_only'] ?? false),
            'enabled_at' => is_string($raw['enabled_at'] ?? null) ? $raw['enabled_at'] : null,
        ];
    }

    public static function put(Tenant $tenant, array $changes): array
    {
        $config = array_merge(self::config($tenant), $changes);
        $branding = $tenant->branding ?? [];
        $branding[self::KEY] = $config;
        $tenant->update(['branding' => $branding]);

        return self::config($tenant);
    }

    /**
     * Switch on or off. Switching ON stamps the moment, which «فقط کاربرانی که بعد از فعال‌سازی عضو
     * شدند» measures from — a shop that runs the gift as a campaign twice gets a fresh cut-off each time.
     */
    public static function setEnabled(Tenant $tenant, bool $on): array
    {
        $config = self::config($tenant);
        $changes = ['enabled' => $on];
        if ($on && ! $config['enabled']) {
            $changes['enabled_at'] = now()->toIso8601String();
        }

        return self::put($tenant, $changes);
    }

    /**
     * Change the kind of gift. A percentage and a Toman figure are different numbers: carrying «50000»
     * over into a percent gift would be an invalid offer the seller did not type, so crossing that
     * line clears the amount and switches the gift off.
     */
    public static function changeType(Tenant $tenant, string $type): array
    {
        $config = self::config($tenant);
        $changes = ['type' => $type];
        if (($config['type'] === self::PERCENT) !== ($type === self::PERCENT)) {
            $changes['amount'] = 0;
            $changes['enabled'] = false;
        }

        return self::put($tenant, $changes);
    }

    /**
     * «فقط کاربرانی که بعد از فعال‌سازی عضو شدند» on or off. Turning the limit on for a gift that is
     * already running measures from NOW, not from some earlier switch-on the seller no longer remembers.
     */
    public static function setNewOnly(Tenant $tenant, bool $on): array
    {
        $config = self::config($tenant);
        $changes = ['new_only' => $on];
        if ($on && ! $config['new_only'] && $config['enabled']) {
            $changes['enabled_at'] = now()->toIso8601String();
        }

        return self::put($tenant, $changes);
    }

    /** Why the gift cannot be switched on yet, or null. Asked by every screen that flips it. */
    public static function cannotEnable(Tenant $tenant): ?string
    {
        $config = self::config($tenant);

        return self::valid($config['type'], $config['amount']) ? null : 'ابتدا مبلغ یا درصد هدیه را تعیین کنید.';
    }

    /** Wipe the offer (the claims are history and stay). */
    public static function reset(Tenant $tenant): void
    {
        $branding = $tenant->branding ?? [];
        unset($branding[self::KEY]);
        $tenant->update(['branding' => $branding]);
    }

    /** Is there something to give right now: on, with a worth that makes sense for its kind? */
    public static function ready(Tenant $tenant): bool
    {
        $config = self::config($tenant);

        return $config['enabled'] && self::valid($config['type'], $config['amount']);
    }

    public static function valid(string $type, int $amount): bool
    {
        return $amount > 0 && ($type !== self::PERCENT || $amount <= 100);
    }

    public static function claimed(Tenant $tenant, BotUser $user): bool
    {
        return JoinGiftClaim::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)->exists();
    }

    /** Did this customer join late enough, when the shop limited the gift to newcomers? */
    public static function eligible(Tenant $tenant, BotUser $user): bool
    {
        $config = self::config($tenant);
        if (! $config['new_only'] || $config['enabled_at'] === null || $user->created_at === null) {
            return true;
        }

        // Compared as instants: `enabled_at` carries its offset, `created_at` is wall-clock in the
        // app's timezone — see the Carbon UTC-shift note in the project memory.
        return $user->created_at->greaterThanOrEqualTo(Carbon::parse($config['enabled_at']));
    }

    /** Should this customer see «🎁 دریافت هدیه عضویت» at all? */
    public static function offeredTo(Tenant $tenant, ?BotUser $user): bool
    {
        if (! self::ready($tenant)) {
            return false;
        }

        return $user === null || (! self::claimed($tenant, $user) && self::eligible($tenant, $user));
    }

    /**
     * Give it. Idempotent: the second call for the same customer answers `claimed`.
     *
     * @return array{status: 'ok'|'claimed'|'off'|'not_eligible'|'error', claim?: JoinGiftClaim}
     */
    public static function claim(Tenant $tenant, BotUser $user): array
    {
        try {
            return DB::transaction(function () use ($tenant, $user): array {
                $locked = BotUser::whereKey($user->id)->lockForUpdate()->first();
                if (! $locked) {
                    return ['status' => 'error'];
                }
                if (self::claimed($tenant, $locked)) {
                    return ['status' => 'claimed'];
                }
                if (! self::ready($tenant)) {
                    return ['status' => 'off'];
                }
                if (! self::eligible($tenant, $locked)) {
                    return ['status' => 'not_eligible'];
                }

                $config = self::config($tenant);
                $claim = JoinGiftClaim::create([
                    'tenant_id' => $tenant->id,
                    'bot_user_id' => $locked->id,
                    'type' => $config['type'],
                    'amount' => $config['amount'],
                ]);

                if ($config['type'] === self::CREDIT) {
                    app(WalletService::class)->credit($locked, $config['amount'], 'adjustment', 'Join gift');
                } else {
                    // The claimer's, and nobody else's. «هر مشتری فقط یک‌بار» is counted per account, so
                    // a gift any account could spend is one gift per account a person cares to open,
                    // all typed into the same invoice — the wheel was farmed exactly that way.
                    $code = $config['type'] === self::PERCENT
                        ? OfferCode::issuePercent($tenant, self::PREFIX, $config['amount'], $config['days'], for: $locked)
                        : OfferCode::issueFixed($tenant, self::PREFIX, $config['amount'], $config['days'], for: $locked);
                    $claim->update(['discount_code_id' => $code->id, 'code' => $code->code]);
                }

                return ['status' => 'ok', 'claim' => $claim->fresh()];
            });
        } catch (UniqueConstraintViolationException) {
            // The other tap won the insert. Nothing was paid twice; this one simply lost the race.
            return ['status' => 'claimed'];
        } catch (Throwable $e) {
            report($e);

            return ['status' => 'error'];
        }
    }

    /** @return array{count: int, credit: int, codes: int} */
    public static function stats(Tenant $tenant): array
    {
        $rows = JoinGiftClaim::where('tenant_id', $tenant->id);

        return [
            'count' => (clone $rows)->count(),
            'credit' => (int) (clone $rows)->where('type', self::CREDIT)->sum('amount'),
            'codes' => (clone $rows)->where('type', '!=', self::CREDIT)->count(),
        ];
    }

    /** «۵۰٬۰۰۰ تومان اعتبار» / «۲۰٪ تخفیف» — what the gift is worth, in words. */
    public static function worth(string $type, int $amount): string
    {
        return match ($type) {
            self::PERCENT => Num::persian((string) $amount).'٪ تخفیف',
            self::FIXED => Ui::toman($amount).' تخفیف',
            default => Ui::toman($amount).' اعتبار کیف پول',
        };
    }
}
