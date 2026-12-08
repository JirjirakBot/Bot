<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Panel;
use App\Models\PanelLeftover;
use App\Panels\Exceptions\PanelRequestFailed;
use App\Panels\PanelAdapterFactory;
use Illuminate\Support\Facades\Cache;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Services the bot deleted on its side while the panel kept them — «🧹 مانده روی پنل».
 *
 * Every delete in the app lets the bot's row go when the panel refuses: the customer asked for the
 * service gone, a refund settled it, the purge gave up after a day of refusals. That is right for
 * the row. It was wrong to stop there, because nothing remembered the user still on the panel —
 * still counted against the seller's quota, still able to connect if it was not expired — and nobody
 * told the seller why. A shop whose panel admin had no `users.delete` permission
 * left a dozen behind every night, with the only trace an ERROR line in a log the seller never sees.
 *
 * So the refusal is written down here, the seller hears about it once a day per panel with the
 * likely fix, and «🧹 مانده روی پنل» on the panel lists them with a retry. The nightly
 * bot:panel-leftovers retries them all, so fixing the permission on the panel is enough: the list
 * empties itself.
 */
final class PanelLeftovers
{
    /** The admin switch for the once-a-day notice (Switches::NOTIFY_ADMIN). */
    public const SWITCH = 'notify_panel_leftovers';

    /** Rows one retry pass works through, per panel. */
    public const RETRY_LIMIT = 200;

    /** A pass stops after this many refusals in a row: the cause is the panel's, not the row's. */
    public const STOP_AFTER_FAILURES = 3;

    /**
     * The panel refused to delete this account and the bot's row is about to go: remember it.
     *
     * Never throws — it sits inside the catch of a delete that must go on. Nothing is recorded for an
     * account the bot did not build (adopted ones stay on the panel by design) or for a refusal that
     * means the user is already gone.
     */
    public static function remember(Account $account, string $source, Throwable $e): void
    {
        try {
            if (! $account->panel || ! $account->builtByBot()) {
                return;
            }
            self::rememberOn($account->panel, (string) $account->external_id, $account->displayName(), $source, $e);
        } catch (Throwable $inner) {
            report($inner);
        }
    }

    /**
     * remember() for a user the bot's row no longer describes — the old half of a location move,
     * where the account was rewritten to the new panel before the old one was asked to let go.
     * The caller has already decided the bot built it.
     */
    public static function rememberOn(Panel $panel, string $externalId, ?string $label, string $source, Throwable $e): void
    {
        try {
            $externalId = trim($externalId);
            if ($externalId === '' || self::alreadyGone($e)) {
                return;
            }

            $row = PanelLeftover::acrossTenants()->firstOrNew(['panel_id' => $panel->id, 'external_id' => $externalId]);
            $row->fill([
                'tenant_id' => $panel->tenant_id,
                'label' => $label !== null ? mb_substr($label, 0, 191) : null,
                'source' => mb_substr($source, 0, 32),
                'reason' => mb_substr($e->getMessage(), 0, 500),
                'attempts' => $row->exists ? $row->attempts + 1 : 1,
                'last_tried_at' => now(),
            ])->save();

            self::notifyOnce($panel, $e->getMessage());
        } catch (Throwable $inner) {
            report($inner);
        }
    }

    /**
     * Ask the panel again. True when the user is off the panel (deleted now, or already gone) and
     * the row was cleared; false when the panel still refuses — the reason is updated.
     */
    public static function retry(PanelLeftover $row): bool
    {
        $panel = $row->panel;
        if (! $panel) {
            $row->delete();

            return true;
        }

        // The name is in use again — a service bought since holds it on this panel. Deleting it now
        // would cut off a paying customer; the leftover is that service, not a stray.
        if (Account::acrossTenants()->where('panel_id', $panel->id)->where('external_id', $row->external_id)->exists()) {
            $row->delete();

            return true;
        }

        try {
            app(PanelAdapterFactory::class)->make($panel)->deleteAccount($row->external_id);
        } catch (Throwable $e) {
            if (self::alreadyGone($e)) {
                $row->delete();

                return true;
            }
            $row->forceFill([
                'attempts' => $row->attempts + 1,
                'reason' => mb_substr($e->getMessage(), 0, 500),
                'last_tried_at' => now(),
            ])->save();

            return false;
        }

        $row->delete();

        return true;
    }

    /**
     * Retry a panel's leftovers, oldest first, stopping once the panel has refused several in a row.
     *
     * @return array{cleared: int, failed: int, left: int}
     */
    public static function retryPanel(Panel $panel, int $limit = self::RETRY_LIMIT): array
    {
        $cleared = $failed = $streak = 0;
        $rows = PanelLeftover::acrossTenants()->where('panel_id', $panel->id)->orderBy('id')->limit($limit)->get();

        foreach ($rows as $row) {
            if (self::retry($row)) {
                $cleared++;
                $streak = 0;

                continue;
            }
            $failed++;
            if (++$streak >= self::STOP_AFTER_FAILURES) {
                break;
            }
        }

        return ['cleared' => $cleared, 'failed' => $failed, 'left' => self::count($panel)];
    }

    public static function count(Panel $panel): int
    {
        return PanelLeftover::acrossTenants()->where('panel_id', $panel->id)->count();
    }

    /**
     * What the seller should do about a refusal, in their words. Read from the panel's own message:
     * PasarGuard names the missing permission, the others at least say 401/403 or time out.
     */
    public static function hint(?string $reason): string
    {
        $r = mb_strtolower((string) $reason);

        return match (true) {
            str_contains($r, 'admin is limited') => 'سهمیهٔ ترافیک ادمینی که ربات با آن به پنل وصل است تمام شده و پنل هر تغییری را رد می‌کند. صاحب پنل باید سهمیهٔ این ادمین را بالا ببرد.',
            str_contains($r, 'permission') || str_contains($r, 'users.delete') || str_contains($r, '403') => 'ادمینی که ربات با آن به پنل وصل است اجازهٔ حذف کاربر را ندارد. روی پنل به این ادمین اجازهٔ حذف کاربر (users.delete) بدهید؛ ربات هر شب دوباره امتحان می‌کند.',
            str_contains($r, '401') || str_contains($r, 'credential') || str_contains($r, 'unauthorized') => 'پنل نام کاربری، رمز یا توکن ربات را قبول نکرد. اطلاعات ورود پنل را در ربات به‌روز کنید.',
            str_contains($r, 'curl error') || str_contains($r, 'timed out') || preg_match('/\b5\d\d\b/', $r) === 1 => 'پنل در آن لحظه در دسترس نبود. ربات هر شب دوباره امتحان می‌کند.',
            default => 'پنل حذف را قبول نکرد. ربات هر شب دوباره امتحان می‌کند.',
        };
    }

    /** A refusal that means the user is not on the panel any more — the end state a delete wants. */
    private static function alreadyGone(Throwable $e): bool
    {
        if ($e instanceof PanelRequestFailed && $e->isNotFound()) {
            return true;
        }

        // «user not found», «client [x] not found», «Obtain (record not found)»: the panels word it
        // differently, and a delete answered with any of them has nothing left to remove.
        return preg_match('/\b(user|client|record)\b[^.]{0,40}\bnot found\b/i', $e->getMessage()) === 1;
    }

    /** One notice per panel per day: a night of refusals is one problem, not a dozen messages. */
    private static function notifyOnce(Panel $panel, string $reason): void
    {
        $tenant = $panel->tenant;
        if (! $tenant || ! $tenant->bot_token || ! $tenant->switch(self::SWITCH, true)) {
            return;
        }
        if (! Cache::add("panel-leftovers-notice:{$panel->id}", 1, now()->addDay())) {
            return;
        }

        $count = self::count($panel);
        AdminNotifier::send($tenant, Ui::screen(
            '🧹 سرویس مانده روی پنل',
            'ربات '.Num::persian((string) $count).' سرویس را در پنل «'.$panel->name.'» حذف کرد، ولی پنل آن‌ها را نگه داشت. هنوز روی پنل هستند و از ظرفیتش کم می‌کنند.',
            '',
            self::hint($reason),
        ), InlineKeyboardMarkup::make()->addRow(
            NoticeAction::button('🧹 مانده روی پنل', "plo:{$panel->id}"),
        ), 'ops');
    }
}
