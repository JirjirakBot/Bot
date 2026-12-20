<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\Cache;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «🔁 انتقال بین کاربران» — how much Toman one customer may send others in a day, and when the owner
 * hears that money is being pooled.
 *
 * Once nine accounts that had never paid moved their lottery wins into one wallet by transfer.
 * A ring of pooled gifts is worth knowing about: the owner is
 * told once a week per wallet when this many different customers have sent it money in seven days.
 * Both are owner settings: a 2,000,000 cap and 3 senders by default, 0 turns either off.
 *
 * And the transfer itself can be switched off: a zero cap means «no cap», not «no transfers», so a
 * shop that wanted the door shut had no way to shut it. `enabled` defaults OFF, for every shop that
 * has not turned it on, existing ones included: transfers are how lottery rings pool their wins, so a
 * shop opts in. Off, WalletService::transfer refuses every one and the «🔄 انتقال موجودی» buttons are
 * not drawn.
 */
final class TransferLimits
{
    public const DEFAULT_CAP = 2_000_000;

    public const DEFAULT_SENDERS = 3;

    public const POOL_DAYS = 7;

    /** What a customer is told when the shop has switched transfers off. */
    public const OFF_TEXT = 'انتقال موجودی در این فروشگاه فعلاً خاموش است.';

    /** @return array{enabled:bool, daily_cap:int, pool_senders:int} */
    public static function forTenant(Tenant $tenant): array
    {
        $raw = (array) ($tenant->branding['transfer_limits'] ?? []);

        return [
            'enabled' => (bool) ($raw['enabled'] ?? false),
            'daily_cap' => max(0, (int) ($raw['daily_cap'] ?? self::DEFAULT_CAP)),
            'pool_senders' => max(0, (int) ($raw['pool_senders'] ?? self::DEFAULT_SENDERS)),
        ];
    }

    /** The rules a reseller's shop inherits from its seller — only a seller edits them. */
    public static function policyFor(Tenant $tenant): array
    {
        return self::forTenant(OfferCode::source($tenant));
    }

    /**
     * Writes the given fields over the current ones: `enabled` as a bool, the two numbers as whole
     * numbers of zero or more. Unknown keys are dropped.
     *
     * @param  array<string, int|bool>  $changes
     */
    public static function save(Tenant $tenant, array $changes): void
    {
        $set = self::forTenant($tenant);
        foreach ($changes as $key => $value) {
            if ($key === 'enabled') {
                $set['enabled'] = (bool) $value;
            } elseif (in_array($key, ['daily_cap', 'pool_senders'], true)) {
                $set[$key] = max(0, (int) $value);
            }
        }
        $branding = $tenant->branding ?? [];
        $branding['transfer_limits'] = $set;
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }

    /** Whether this shop's customers may send each other money at all (a reseller follows its seller). */
    public static function enabled(Tenant $tenant): bool
    {
        return self::policyFor($tenant)['enabled'];
    }

    /** Toman this customer has sent to others today. */
    public static function sentToday(BotUser $user): int
    {
        return (int) -WalletTransaction::where('bot_user_id', $user->id)->where('amount', '<', 0)
            ->whereNotNull('meta->transfer_to')->where('created_at', '>=', today())->sum('amount');
    }

    /** Why this transfer may not go now, in Persian — or null. Called under the sender's row lock. */
    public static function refusal(Tenant $tenant, BotUser $sender, int $amount): ?string
    {
        $policy = self::policyFor($tenant);
        if (! $policy['enabled']) {
            return self::OFF_TEXT;
        }
        $cap = $policy['daily_cap'];
        if ($cap <= 0 || ($sent = self::sentToday($sender)) + $amount <= $cap) {
            return null;
        }
        $left = max(0, $cap - $sent);

        return $left > 0
            ? 'سقف انتقال روزانه '.AdminFormat::money($cap).' است؛ امروز تا '.AdminFormat::money($left).' دیگر می‌توانید انتقال دهید.'
            : 'سقف انتقال امروز شما پر شده است. فردا دوباره امتحان کنید.';
    }

    /**
     * After a transfer lands: if this many different customers have sent `$recipient` money in the
     * last seven days, tell the owner — once per wallet per week, with who sent what.
     */
    public static function watchPooling(Tenant $tenant, BotUser $recipient): void
    {
        $threshold = self::policyFor($tenant)['pool_senders'];
        if ($threshold <= 0) {
            return;
        }
        $rows = WalletTransaction::where('bot_user_id', $recipient->id)->where('amount', '>', 0)
            ->whereNotNull('meta->transfer_from')->where('created_at', '>=', now()->subDays(self::POOL_DAYS))
            ->get(['amount', 'meta']);
        $bySender = [];
        foreach ($rows as $row) {
            $from = (int) ($row->meta['transfer_from'] ?? 0);
            $bySender[$from] = ($bySender[$from] ?? 0) + (int) $row->amount;
        }
        if (count($bySender) < $threshold) {
            return;
        }
        $key = "xferpool:{$tenant->id}:{$recipient->id}";
        if (! Cache::add($key, 1, now()->addDays(self::POOL_DAYS))) {
            return;
        }

        $senders = BotUser::whereIn('id', array_keys($bySender))->get()->keyBy('id');
        arsort($bySender);
        $lines = [
            Ui::field('🎯', 'گیرنده', e(self::who($recipient))),
            Ui::field('👥', 'فرستنده‌ها در '.Num::persian((string) self::POOL_DAYS).' روز', Num::persian((string) count($bySender))),
            Ui::field('💰', 'جمع دریافتی', AdminFormat::money(array_sum($bySender))),
            '',
        ];
        foreach (array_slice($bySender, 0, 10, true) as $id => $sum) {
            $lines[] = '• '.e(self::who($senders[$id] ?? null)).' — '.AdminFormat::money($sum);
        }
        $lines[] = '';
        $lines[] = 'چند حساب پول‌شان را در یک کیف پول جمع کرده‌اند — شکل معمول حساب‌هایی که برای جایزه و هدیه ساخته می‌شوند. موجودی هدیه با انتقال هدیه می‌ماند و ارز نمی‌خرد؛ اگر مشکوک است، حساب را بررسی کنید.';

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('👤 حساب گیرنده', callback_data: "auser:{$recipient->id}"))
            ->addRow(InlineKeyboardButton::make('🔁 تنظیم انتقال‌ها', callback_data: 'admin:xferlim'));
        try {
            AdminNotifier::send($tenant, Ui::screen('👥 جمع شدن پول در یک کیف پول', ...$lines), $kb, stream: 'sales', scope: 'finance');
        } catch (Throwable $e) {
            report($e);
            Cache::forget($key);   // not told: the next transfer into it tries again
        }
    }

    private static function who(?BotUser $user): string
    {
        if (! $user) {
            return '—';
        }

        return trim(($user->first_name ?? '').($user->username ? ' @'.$user->username : '')).' ('.$user->telegram_id.')';
    }
}
