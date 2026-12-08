<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\ResellerApplication;
use App\Models\Tenant;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «⚡️ تأیید خودکار درخواست نمایندگی» — an application that meets EVERY criterion the owner set is
 * approved at once, through the same ResellerApplications::approve() a tap on «✅ تأیید» runs (so it
 * gets the same default level/terms from ResellerProgram::activate(), the same ticket note, audit line
 * and customer notice). One that fails stays pending, and its card lists what it failed.
 *
 * Off by default. Criteria live in `branding.reseller_program.auto_approve`; a 0 means «بدون شرط».
 * `phone` and `not_banned` are yes/no. Each is typed/flipped one at a time (ResellerAutoApprovalScreen).
 */
final class ResellerAutoApproval
{
    /** Numeric criteria: key => [label, default, max, unit]. 0 = no condition. */
    public const NUMBERS = [
        'min_age_days' => ['حداقل سن حساب در ربات', 0, 3650, 'روز'],
        'min_orders' => ['حداقل خرید پرداخت‌شده', 0, 100000, 'خرید'],
        'min_spend' => ['حداقل مجموع خرید', 0, 100_000_000_000, 'تومان'],
        'no_refund_days' => ['بدون بازپرداخت در … روز اخیر', 0, 3650, 'روز'],
    ];

    /** @return array{on:bool, min_age_days:int, min_orders:int, min_spend:int, no_refund_days:int, phone:bool, not_banned:bool} */
    public static function settings(Tenant $tenant): array
    {
        $raw = ResellerProgram::forTenant($tenant)['auto_approve'];
        $out = ['on' => (bool) ($raw['on'] ?? false), 'phone' => (bool) ($raw['phone'] ?? false), 'not_banned' => (bool) ($raw['not_banned'] ?? true)];
        foreach (self::NUMBERS as $key => [, $default, $max]) {
            $out[$key] = max(0, min($max, (int) ($raw[$key] ?? $default)));
        }

        return $out;
    }

    public static function save(Tenant $tenant, string $key, mixed $value): void
    {
        $settings = self::settings($tenant);
        $settings[$key] = $value;
        ResellerProgram::save($tenant, ['auto_approve' => $settings]);
    }

    /**
     * The criteria this person does NOT meet, as Persian lines; empty = all met.
     *
     * @return list<string>
     */
    public static function failures(Tenant $tenant, BotUser $user): array
    {
        $s = self::settings($tenant);
        $failed = [];

        if ($s['not_banned'] && $user->is_banned) {
            $failed[] = '⛔️ کاربر مسدود است';
        }
        if ($s['min_age_days'] > 0) {
            $days = $user->created_at ? (int) floor($user->created_at->diffInDays(now(), true)) : 0;
            if ($days < $s['min_age_days']) {
                $failed[] = '🗓 سن حساب '.Num::persian((string) $days).' روز (لازم: '.Num::persian((string) $s['min_age_days']).')';
            }
        }
        if ($s['min_orders'] > 0 || $s['min_spend'] > 0) {
            $sales = Order::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)->sales();
            $count = (clone $sales)->count();
            $sum = (int) (clone $sales)->sum('amount');
            if ($s['min_orders'] > 0 && $count < $s['min_orders']) {
                $failed[] = '🛒 '.Num::persian((string) $count).' خرید (لازم: '.Num::persian((string) $s['min_orders']).')';
            }
            if ($s['min_spend'] > 0 && $sum < $s['min_spend']) {
                $failed[] = '💰 مجموع خرید '.number_format($sum).' (لازم: '.number_format($s['min_spend']).' تومان)';
            }
        }
        if ($s['phone'] && $user->phone_verified_at === null) {
            $failed[] = '📱 شمارهٔ تلفن تأیید نشده';
        }
        if ($s['no_refund_days'] > 0) {
            $refunds = Order::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)
                ->where('status', 'refunded')->where('refunded_at', '>=', now()->subDays($s['no_refund_days']))->count();
            if ($refunds > 0) {
                $failed[] = '↩️ '.Num::persian((string) $refunds).' بازپرداخت در '.Num::persian((string) $s['no_refund_days']).' روز اخیر';
            }
        }

        return $failed;
    }

    /** The criteria as a one-line-each summary for the settings screen. @return list<string> */
    public static function summary(Tenant $tenant): array
    {
        $s = self::settings($tenant);
        $none = 'بدون شرط';
        $n = fn (int $v, string $unit): string => $v > 0 ? Num::persian((string) $v).' '.$unit : $none;

        return [
            Ui::field('🗓', 'حداقل سن حساب', $n($s['min_age_days'], 'روز')),
            Ui::field('🛒', 'حداقل خرید', $n($s['min_orders'], 'خرید')),
            Ui::field('💰', 'حداقل مجموع خرید', $s['min_spend'] > 0 ? number_format($s['min_spend']).' تومان' : $none),
            Ui::field('📱', 'تأیید شماره', $s['phone'] ? 'لازم' : $none),
            Ui::field('⛔️', 'مسدود نباشد', $s['not_banned'] ? 'لازم' : $none),
            Ui::field('↩️', 'بدون بازپرداخت', $s['no_refund_days'] > 0 ? 'در '.Num::persian((string) $s['no_refund_days']).' روز اخیر' : $none),
        ];
    }

    /**
     * At least one criterion a throwaway account cannot meet on its first day: account age, paid
     * purchases or total spend. Without one, «on» would approve every applicant — and «recheck» up to
     * 200 at once — which is how a referral ring got its accounts through elsewhere.
     *
     * @param  array<string, mixed>  $s
     */
    public static function hasEvidence(array $s): bool
    {
        return (int) ($s['min_age_days'] ?? 0) > 0 || (int) ($s['min_orders'] ?? 0) > 0 || (int) ($s['min_spend'] ?? 0) > 0;
    }

    /** What a pending application's card adds: why it was not approved automatically; null when the feature is off. */
    public static function cardLines(Tenant $tenant, ResellerApplication $app): ?array
    {
        if (! self::settings($tenant)['on'] || $app->botUser === null) {
            return null;
        }
        $failed = self::failures($tenant, $app->botUser);

        return $failed === []
            ? ['⚡️ همهٔ شرط‌های تأیید خودکار را دارد.']
            : ['⚡️ تأیید خودکار انجام نشد — شرط‌های ناموفق:', ...array_map(fn (string $l) => '   • '.$l, $failed)];
    }

    /**
     * Approve a PENDING application if the switch is on and every criterion holds.
     *
     * @return bool true when the application was approved by this call
     */
    public static function attempt(Nutgram $bot, ResellerApplication $app): bool
    {
        $tenant = $app->tenant;
        if ($tenant === null || ! $app->isPending() || ! self::settings($tenant)['on'] || $app->botUser === null) {
            return false;
        }
        // No evidence, no automatic yes: «not banned» and «no refunds» pass a brand-new account.
        if (! self::hasEvidence(self::settings($tenant))) {
            return false;
        }
        if (self::failures($tenant, $app->botUser) !== []) {
            return false;
        }
        if (ResellerApplications::approve($bot, $app, 0, null, true) !== null) {
            return false;
        }

        AuditLog::record($tenant->id, 'reseller.auto_approved', null, $app->reseller, ['application' => $app->id]);
        try {
            AdminNotifier::send(
                $tenant,
                Ui::screen('✅ تأیید خودکار نمایندگی',
                    ResellerApplications::whoLine($app->botUser),
                    'درخواست #'.$app->id.' همهٔ شرط‌های تأیید خودکار را داشت و با شرایط پیش‌فرض برنامهٔ نمایندگی تأیید شد.',
                    '',
                    ...self::summary($tenant),
                ),
                InlineKeyboardMarkup::make()->addRow(NoticeAction::button('📋 پروندهٔ درخواست', "rapp:{$app->id}")),
                'resellers',
            );
        } catch (Throwable $e) {
            report($e);
        }

        return true;
    }
}
