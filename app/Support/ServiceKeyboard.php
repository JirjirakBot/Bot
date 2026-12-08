<?php

namespace App\Support;

use App\Models\Account;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Buttons for a notification about ONE specific service.
 *
 * Naming the service in the text is only half the job: without a way to open it, the customer
 * still has to go back to the bot, find «📦 سرویس‌های من» and pick the right config out of a
 * list. Every service notification gets a direct route to that service and to its link + QR.
 */
final class ServiceKeyboard
{
    /**
     * Every button here goes through NoticeAction, because every caller of this class is a
     * NOTIFICATION and not a screen.
     *
     * `svc:` and its neighbours are drawn with `editMessageText`, so a raw callback replaced the
     * message the button was attached to — and the messages this keyboard hangs on are the config
     * DELIVERY («لینک و کانفیگ»), the traffic warnings, the expiry reminders and the
     * sharing/capacity notices. A customer tapping «📦 مشاهده سرویس» on the delivery message
     * therefore watched their own subscription link be replaced by a service screen, with no way to
     * get it back; the same tap on an 80%-usage warning erased the warning.
     *
     * A notification is a record. The screen opens beneath it instead.
     */
    /**
     * @param  array<string, string>  $primary  label => callback_data, each on its own row above
     *                                          the standard view/link pair (e.g. renew, add volume)
     */
    public static function forAccount(Account $account, array $primary = []): InlineKeyboardMarkup
    {
        $kb = InlineKeyboardMarkup::make();

        foreach ($primary as $label => $callback) {
            $kb->addRow(NoticeAction::button($label, $callback));
        }

        $kb->addRow(
            NoticeAction::button('📦 مشاهده سرویس', "svc:{$account->id}"),
            NoticeAction::button('🔗 لینک و QR', "svclink:{$account->id}"),
        );

        // A WGPanel service also has the panel's own mobile page (usage, days left, QR, app links).
        if ($page = WgSubscriptionPage::button($account)) {
            $kb->addRow($page);
        }

        return $kb;
    }
}
