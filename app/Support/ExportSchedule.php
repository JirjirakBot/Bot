<?php

namespace App\Support;

use App\Bot\Kernel\Guards;
use App\Models\Tenant;
use Illuminate\Support\Carbon;

/**
 * «⏱ بکاپ خودکار» — the shop export, on a timer (branding['export_schedule']).
 *
 * The export a shop owner builds by hand from «📦 خروجی کامل اطلاعات», built every N hours by
 * `bot:scheduled-exports` and delivered to the «💾 بکاپ اطلاعات» notification channel — or, when the
 * shop has not pointed that stream anywhere, to the owner and full admins in private. Never to a
 * scoped admin: see NotificationChannels::OWNER_ONLY for why the destination is the owner's to set.
 *
 * ── Hours, from a fixed list ────────────────────────────────────────────────────────────────
 *
 * Two hours is the floor: the export reads every table the shop has, on the bulk queue it shares
 * with broadcasts, and «every hour» on a big shop would keep that queue busy permanently for a file
 * nobody can read that often. The list is the whole UI — one tap per choice, nothing typed.
 */
final class ExportSchedule
{
    private const KEY = 'export_schedule';

    /** The intervals offered, in hours. */
    public const HOURS = [2, 4, 6, 12, 24];

    /**
     * Slack on «due», so a run that fired at 10:00:40 is due again at the 12:00 tick rather than at
     * 12:10 — the cron runs every ten minutes and its own start time drifts by seconds.
     */
    private const SLACK_MINUTES = 5;

    /** @return array{enabled:bool, every_hours:int, last_run_at:?string} */
    public static function forTenant(Tenant $tenant): array
    {
        $raw = is_array($tenant->branding[self::KEY] ?? null) ? $tenant->branding[self::KEY] : [];
        $hours = (int) ($raw['every_hours'] ?? 24);

        return [
            'enabled' => (bool) ($raw['enabled'] ?? false),
            'every_hours' => in_array($hours, self::HOURS, true) ? $hours : 24,
            'last_run_at' => isset($raw['last_run_at']) && is_string($raw['last_run_at']) ? $raw['last_run_at'] : null,
        ];
    }

    /** @param array<string,mixed> $settings */
    public static function save(Tenant $tenant, array $settings): void
    {
        $merged = array_merge(self::forTenant($tenant), $settings);
        $branding = $tenant->branding ?? [];
        $branding[self::KEY] = [
            'enabled' => (bool) $merged['enabled'],
            'every_hours' => in_array((int) $merged['every_hours'], self::HOURS, true) ? (int) $merged['every_hours'] : 24,
            'last_run_at' => $merged['last_run_at'],
        ];
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }

    public static function lastRun(Tenant $tenant): ?Carbon
    {
        $at = self::forTenant($tenant)['last_run_at'];

        try {
            return $at ? Carbon::parse($at)->setTimezone(config('app.timezone')) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** When the next run is due: now for a schedule that has never run. */
    public static function nextRun(Tenant $tenant): ?Carbon
    {
        $s = self::forTenant($tenant);
        if (! $s['enabled']) {
            return null;
        }
        $last = self::lastRun($tenant);

        return $last ? $last->copy()->addHours($s['every_hours']) : now();
    }

    public static function isDue(Tenant $tenant): bool
    {
        $next = self::nextRun($tenant);

        return $next !== null && $next->lte(now()->addMinutes(self::SLACK_MINUTES));
    }

    public static function markRun(Tenant $tenant): void
    {
        self::save($tenant, ['last_run_at' => now()->toIso8601String()]);
    }

    /** Off — by the owner, or by the schedule itself when its channel will no longer take the file. */
    public static function switchOff(Tenant $tenant): void
    {
        self::save($tenant, ['enabled' => false]);
    }

    /**
     * Where a run goes: the «💾 بکاپ اطلاعات» channel (and its topic), or else every full admin's DM.
     *
     * @return list<array{chat_id:int, thread_id:?int}>
     */
    public static function destinations(Tenant $tenant): array
    {
        if ($channel = NotificationChannels::for($tenant, 'backups')) {
            return [['chat_id' => $channel['chat_id'], 'thread_id' => $channel['thread_id']]];
        }

        return array_map(fn (int $id) => ['chat_id' => $id, 'thread_id' => null], self::fullAdminChats($tenant));
    }

    /**
     * The owner and full admins, by chat id — the only people a file with every customer in it may
     * reach, and the ones told when the schedule switches itself off.
     *
     * @return list<int>
     */
    public static function fullAdminChats(Tenant $tenant): array
    {
        $guards = app(Guards::class);
        $out = [];
        foreach ((array) ($tenant->branding['admin_ids'] ?? []) as $id) {
            $id = (int) $id;
            if ($id > 0 && $guards->isFullAdmin($tenant, $id)) {
                $out[$id] = $id;
            }
        }

        return array_values($out);
    }

    /** One line for the screen: where the next file will land. */
    public static function destinationLabel(Tenant $tenant): string
    {
        if ($channel = NotificationChannels::for($tenant, 'backups')) {
            return 'کانال «'.Ui::label($channel['title'] ?: 'بکاپ', 40).'»'
                .($channel['topic_name'] ? ' · تاپیک «'.Ui::label($channel['topic_name'], 30).'»' : '');
        }

        return 'پیوی مالک و ادمین‌های کامل ('.Num::persian((string) count(self::destinations($tenant))).' نفر)';
    }
}
