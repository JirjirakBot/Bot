<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Tenant;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;

/**
 * A button on a NOTIFICATION that opens a screen, without eating the notification.
 *
 * Almost every screen in this bot is drawn with `editMessageText`: a tap replaces the message it was
 * on, which is what makes the admin panel feel like one surface instead of a growing transcript. That
 * is right for navigation and wrong for a notification, and nothing in the codebase drew the
 * distinction — so «👤 پروندهٔ کاربر» on a new-member alert, «💬 مشاهده و پاسخ» on a new-ticket alert
 * and «بررسی درخواست» on a refund alert all DESTROYED the alert they were attached to. The seller
 * reported it as the message vanishing: «اون گزینه که برای کاربر جدید گذاشتی، وقتی از گزینه‌ها
 * استفاده میکنم کلا پیام از بین میره» / «پیام ورود کاربر جدید تبدیل به منو ربات میشه».
 *
 * A notification is a RECORD. It is the shop's log of something that happened, it is what an admin
 * scrolls back to, and it is often the only place a customer's id was written down. Consuming it to
 * render a screen loses information that cannot be recovered — and the same tap by a second admin
 * then finds nothing there.
 *
 * ── Why a wrapper and not a send-mode variant of each screen ────────────────────────────────
 *
 * The same reasoning EditFallback records for a related problem: a screen cannot know what kind of
 * message it is sitting on, and there is no per-screen fix that scales to 445 edit sites. So the
 * mechanism is `SyntheticTap` — post an anchor message the bot owns, then hand Nutgram a
 * callback_query pointing at THAT — and the screen's own `editMessageText` lands on the anchor. The
 * notification is untouched, the screen appears beneath it, and no screen needed a second code path.
 *
 * One callback (`notice:{target}`) carries every target, so a new notification button costs a
 * `NoticeAction::button()` call and nothing else. `{target}` keeps its own colons — `notice:auser:42`
 * routes to `auser:42` — which is why the registration must be the last-matching, most specific
 * pattern rather than one that could swallow a bare `notice`.
 */
final class NoticeAction
{
    /** The prefix a notification button's callback data carries. */
    public const PREFIX = 'notice:';

    /**
     * A notification button that opens `$target` beside the notification rather than over it.
     *
     * `$target` is ordinary callback data — `auser:42`, `aticket:7`, `refreq:3` — so a notification
     * offers exactly the screens the rest of the panel does, with no parallel routing table.
     */
    public static function button(string $label, string $target, ?string $style = null): InlineKeyboardButton
    {
        return InlineKeyboardButton::make($label, callback_data: self::PREFIX.$target, style: $style);
    }

    /**
     * The screen a `notice:` tap wants, or null when there is nothing behind the prefix.
     *
     * Rejected rather than passed through: an empty target would open the bot's default screen, and
     * a notification whose button silently drew the main menu is how this bug looked to the seller in
     * the first place.
     */
    public static function target(string $data): ?string
    {
        $target = str_starts_with($data, self::PREFIX)
            ? substr($data, strlen(self::PREFIX))
            : $data;

        $target = trim($target);

        // Nothing recursive: a `notice:notice:…` would post two anchors for one tap.
        while (str_starts_with($target, self::PREFIX)) {
            $target = trim(substr($target, strlen(self::PREFIX)));
        }

        return $target !== '' ? $target : null;
    }

    /**
     * The same target, as THIS bot can open it.
     *
     * The alerts are written once, with the owner's screens — every sale alert carries «📦 سرویس»
     * (`asvc:`) and «👤 مشتری» (`auser:`) — and a reseller's own bot receives them too. Those
     * screens are owner-only, so inside a reseller bot the tap was redirected to the reseller menu:
     * the button answered, with something else entirely. The reseller's own view of the same
     * customer is «👥 مشتریان من» (`rcu…`), where ReviewKeyboard already sends a receipt alert.
     *
     * A service resolves to its owner within this tenant only; one that is not this shop's maps to
     * the reseller's customer list rather than to anybody's card.
     */
    public static function forTenant(string $target, Tenant $tenant): string
    {
        if ($tenant->type !== 'reseller' || ! preg_match('/^(auser|ausmsg|asvc|asvcsend):(\d+)$/', $target, $m)) {
            return $target;
        }

        return match ($m[1]) {
            'auser' => "rcuu:{$m[2]}",
            'ausmsg' => "rcumsg:{$m[2]}",
            // A reseller's services view is read-only — there is no resend from a reseller bot — so
            // the service's own customer and their services is the nearest thing that is theirs.
            default => ($owner = Account::where('tenant_id', $tenant->id)->whereKey((int) $m[2])->value('bot_user_id'))
                ? "rcusvc:{$owner}"
                : 'rcu',
        };
    }
}
