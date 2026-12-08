<?php

namespace App\Support;

use App\Models\Panel;
use App\Panels\PanelAdapterFactory;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * The limits a panel puts on the admin this bot logs in as — read every fifteen minutes and acted
 * on BEFORE a customer pays, not after.
 *
 * PasarGuard gives each admin a traffic quota across every user it creates. When it is spent the
 * admin is «limited»: every write is refused, so a purchase, a renewal or an add-on takes the
 * customer's money and then fails on the panel (a dozen paid orders in a quarter, refunded by
 * hand). One shop's panel sat limited with over a hundred users on it and nobody in the shop knew.
 *
 * While a panel is limited it stops selling exactly the way a spent sale quota does (PanelQuota):
 * out of the buy menu and the free test, and renewals and add-ons closed (Panel::renewable(),
 * Panel::acceptsWrites()). The services on it are not touched. The owner is told when it crosses
 * 80%, when it is limited, when it recovers, and once if the admin may not delete users — the cause
 * behind «🧹 مانده روی پنل» (PanelLeftovers).
 *
 * Kept on the panel's own meta: `admin_limits` (the reading and what has been announced) and the
 * top-level `writes_blocked` flag the SQL sale filter reads (Panel::scopeWithinSaleQuota()).
 */
final class PanelAdminLimits
{
    /** Share of the admin's quota at which the owner is warned… */
    public const NEAR = 0.8;

    /** …and below which the warning is re-armed (a panel hovering at 80% is warned once, not hourly). */
    public const NEAR_RESET = 0.7;

    /** The owner's alert switch — the existing «📦 هشدار نزدیک‌شدن به ظرفیت پنل». */
    public const SWITCH = 'notify_capacity';

    /** Panel types whose API reports the admin's limits. */
    public const TYPES = ['pasarguard'];

    public static function supports(Panel $panel): bool
    {
        return in_array($panel->type, self::TYPES, true);
    }

    /**
     * Read the panel and record what it says. Returns the reading, or null when the panel could not
     * be asked — the last known state is then kept, never cleared on a guess.
     *
     * @return array<string,mixed>|null
     */
    public static function refresh(Panel $panel): ?array
    {
        if (! self::supports($panel)) {
            // A panel whose type changed after a reading keeps no block it can never clear.
            if (self::blocked($panel)) {
                $panel->stampMeta(['writes_blocked' => false]);
                $panel->refresh();
            }

            return null;
        }

        try {
            $adapter = app(PanelAdapterFactory::class)->make($panel);
            $reading = method_exists($adapter, 'adminLimits') ? $adapter->adminLimits() : null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        if (! is_array($reading)) {
            return null;
        }

        $before = self::state($panel);
        $alerted = is_array($before['alerted'] ?? null) ? $before['alerted'] : [];
        // An announcement counts as made only once it reached somebody: with the switch off or the
        // send failing it stays owed, so an owner who turns the alert on later still hears it.
        foreach (self::notices($panel, $reading, $alerted) as [$text, $key]) {
            if (self::notify($panel, $text)) {
                $alerted[$key] = true;
            }
        }

        $panel->stampMeta([
            'admin_limits' => $reading + ['at' => now()->toIso8601String(), 'alerted' => $alerted],
            'writes_blocked' => (bool) $reading['limited'],
        ]);
        $panel->refresh();

        return $reading;
    }

    /** The last reading, or an empty array when the panel has never been read. */
    public static function state(Panel $panel): array
    {
        $state = $panel->meta['admin_limits'] ?? null;

        return is_array($state) ? $state : [];
    }

    /** Is the panel refusing every write right now (by its last reading)? */
    public static function blocked(Panel $panel): bool
    {
        return (bool) ($panel->meta['writes_blocked'] ?? false);
    }

    /** Share of the admin's quota spent, or null when the admin has no quota. */
    public static function share(array $state): ?float
    {
        $limit = $state['limit_bytes'] ?? null;
        $used = $state['used_bytes'] ?? null;

        return is_numeric($limit) && (int) $limit > 0 && is_numeric($used) ? (int) $used / (int) $limit : null;
    }

    /**
     * Lines for the panel card — only what the seller needs to know about.
     *
     * @return list<string>
     */
    public static function cardLines(Panel $panel): array
    {
        $s = self::state($panel);
        if ($s === []) {
            return [];
        }

        $lines = [];
        if (self::blocked($panel)) {
            $lines[] = '⛔️ سهمیهٔ ادمین پنل تمام شده؛ فروش، تمدید و افزودنی روی این سرور متوقف است.';
        } elseif (($share = self::share($s)) !== null) {
            $lines[] = ($share >= self::NEAR ? '⚠️' : '🧮').' سهمیهٔ ادمین پنل: '.self::gb($s['used_bytes']).' از '.self::gb($s['limit_bytes']).' گیگ ('.Num::persian((string) (int) floor($share * 100)).'٪)';
        }
        if (is_numeric($s['expire_max_seconds'] ?? null) && (int) $s['expire_max_seconds'] > 0) {
            $lines[] = '⏳ پنل انقضا را حداکثر تا '.Num::persian((string) intdiv((int) $s['expire_max_seconds'], 86400)).' روز آینده قبول می‌کند.';
        }
        if (($s['can_delete'] ?? null) === false) {
            $lines[] = '🗑 ادمین ربات روی پنل اجازهٔ حذف کاربر ندارد.';
        }

        return $lines;
    }

    /**
     * The announcements this reading owes, and the updated record of what has been said.
     *
     * @param  array<string,bool>  $alerted  by reference: what has been announced so far
     * @return list<array{0: string, 1: string}> [text, the `alerted` key it sets once delivered]
     */
    private static function notices(Panel $panel, array $reading, array &$alerted): array
    {
        $out = [];
        $name = '«'.$panel->name.'»';
        $share = self::share($reading);

        if ($reading['limited']) {
            if (empty($alerted['limited'])) {
                $out[] = [Ui::screen(
                    '⛔️ سهمیهٔ ادمین پنل تمام شد',
                    'ادمینی که ربات با آن به پنل '.$name.' وصل است به سقف ترافیکش رسیده و پنل هر ساخت و تمدیدی را رد می‌کند.'
                        .(($reading['disconnects'] ?? false) ? ' کاربران این ادمین روی پنل همین حالا قطع هستند.' : ''),
                    '',
                    'ربات فروش، تمدید و افزودنی روی این سرور را متوقف کرد تا از مشتری پولی گرفته نشود که پنل قبولش نمی‌کند.',
                    'صاحب پنل باید سهمیهٔ این ادمین را بالا ببرد یا مصرفش را صفر کند؛ بعد از آن ربات خودش فروش را باز می‌کند.',
                ), 'limited'];
            }
        } elseif (! empty($alerted['limited'])) {
            $out[] = [Ui::screen('✅ پنل دوباره قبول می‌کند', 'سهمیهٔ ادمین پنل '.$name.' آزاد شد؛ فروش، تمدید و افزودنی روی این سرور دوباره باز است.'), 'recovered'];
            $alerted['limited'] = false;
            $alerted['near'] = $share !== null && $share >= self::NEAR_RESET;
        }

        if (! $reading['limited'] && $share !== null) {
            if ($share >= self::NEAR && empty($alerted['near'])) {
                $out[] = [Ui::screen(
                    '⚠️ سهمیهٔ ادمین پنل رو به اتمام است',
                    'ادمین ربات روی پنل '.$name.' '.Num::persian((string) (int) floor($share * 100)).'٪ سهمیه‌اش را مصرف کرده ('.self::gb($reading['used_bytes']).' از '.self::gb($reading['limit_bytes']).' گیگ).',
                    'وقتی تمام شود، پنل هیچ ساخت و تمدیدی را قبول نمی‌کند'.(($reading['disconnects'] ?? false) ? ' و کاربرانش قطع می‌شوند' : '').'. پیش از آن از صاحب پنل بخواهید سهمیه را بالا ببرد.',
                ), 'near'];
            } elseif ($share < self::NEAR_RESET) {
                $alerted['near'] = false;
            }
        }

        if (($reading['can_delete'] ?? null) === false) {
            if (empty($alerted['no_delete'])) {
                $out[] = [Ui::screen(
                    '🗑 ادمین ربات اجازهٔ حذف ندارد',
                    'ادمینی که ربات با آن به پنل '.$name.' وصل است اجازهٔ حذف کاربر (users.delete) ندارد؛ سرویس‌هایی که در ربات حذف یا منقضی می‌شوند روی پنل می‌مانند و ظرفیتش را می‌گیرند.',
                    'روی پنل این اجازه را به ادمین ربات بدهید.',
                ), 'no_delete'];
            }
        } elseif (($reading['can_delete'] ?? null) === true) {
            $alerted['no_delete'] = false;
        }

        return $out;
    }

    private static function notify(Panel $panel, string $text): bool
    {
        $tenant = $panel->tenant;
        if (! $tenant || ! $tenant->bot_token || ! $tenant->switch(self::SWITCH, true)) {
            return false;
        }

        return AdminNotifier::send($tenant, $text, InlineKeyboardMarkup::make()->addRow(
            NoticeAction::button('🖥 پنل', "apanel:{$panel->id}"),
        ), 'ops') > 0;
    }

    private static function gb(mixed $bytes): string
    {
        return Num::persian((string) (int) round(((int) $bytes) / 1073741824));
    }
}
