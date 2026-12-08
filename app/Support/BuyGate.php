<?php

namespace App\Support;

use App\Bot\Kernel\Guards;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Tenant;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * What a shop may require of someone BEFORE it will sell to them.
 *
 * Two conditions, both opt-in per shop: join our channels, and give us a phone number. They are not
 * authorisation — Guards answers «may this person do this» — they are a seller's terms of entry, and
 * they belong together because they are checked together at the top of every purchase path.
 *
 * Both return a bool AND draw the way forward when they refuse, which is deliberate. A gate that only
 * said «no» would leave a customer holding a bot that has stopped responding for reasons it will not
 * explain; the join buttons and the share-contact keyboard ARE the answer to «why can I not buy».
 *
 * ── Why both fail OPEN when they cannot tell ────────────────────────────────────────────────
 *
 * Membership is read with getChatMember, which fails if the bot is not an admin of the channel — a
 * common and entirely innocent misconfiguration on the seller's side. Treating «cannot verify» as
 * «not a member» would close the shop to everybody the moment a seller demoted the bot, so an
 * unverifiable channel does not block. The seller's own setup screen is where that gets caught, not
 * a customer's checkout.
 */
final class BuyGate
{
    /**
     * Invite-only shops: has this person actually been invited?
     *
     * «محدود کردن ورود به لینک دعوت اختصاصی» — a shop that grows only through its own customers, so a
     * stranger who finds the bot by its username gets a closed door rather than a storefront. Off by
     * default, because it is the one setting that turns away paying customers.
     *
     * Four exemptions, and each is a way the naive version locks out somebody the seller wanted:
     *
     *  • **an existing customer** — the rule arrives after they bought. Reading «no referrer» as «not
     *    invited» would shut the shop on every customer the seller already has, which is how this
     *    kind of switch gets turned straight back off.
     *  • **an admin or staff member** — they reach the bot to run it, not through a friend's link.
     *  • **a reseller** — approved by the seller directly; there is no link they could have used.
     *  • **anyone who already carries a referrer**, which is the whole point.
     *
     * Draws the closed door itself, with the support id when the shop publishes one, because «ask
     * somebody for a link» is only actionable if there is somebody to ask.
     */
    /**
     * Has this person actually bought something here — the «already a customer» half of the door?
     *
     * It was «has ANY order», and an order is cheap to come by: picking an amount on «👛 کیف پول»
     * opens a pending top-up before anything is paid. A stranger turned away at /start, holding an
     * old wallet button from a broadcast, tapped «۵۰٬۰۰۰» and was a customer from then on — free
     * test, wheel and menu included — without paying a toman. A sale that was paid (or paid and
     * refunded) counts; an unpaid invoice and a wallet top-up do not.
     */
    private static function hasBought(BotUser $user): bool
    {
        $orders = $user->orders()->whereIn('status', [...Order::PAID_STATES, 'refunded']);

        return JsonFlag::isNotTrue($orders, 'meta->wallet_topup')->exists();
    }

    /**
     * May this person in at all? The decision behind invited(), with nothing sent — the mini app's
     * free-value endpoints (trial, gift, wheel) ask this and refuse with REFUSAL themselves.
     */
    public static function admitted(Tenant $tenant, BotUser $user): bool
    {
        if (! Switches::enabled($tenant, 'invite_only')) {
            return true;
        }

        return (bool) ($user->referrer_id
            || app(Guards::class)->isAdmin($tenant, (int) $user->telegram_id)
            || $user->reseller
            || self::hasBought($user)
            || $user->accounts()->exists());
    }

    /** The first line of what an invite-only shop tells somebody it turned away. */
    public const REFUSAL = 'ورود به این فروشگاه فقط با «لینک دعوت» یکی از مشتریان فعلی امکان‌پذیر است.';

    public static function invited(Nutgram $bot, Tenant $tenant, BotUser $user): bool
    {
        if (self::admitted($tenant, $user)) {
            return true;
        }

        $support = trim((string) ($tenant->branding['support'] ?? ''));
        $lines = [
            self::REFUSAL,
            '',
            'اگر لینک دعوت دارید، روی همان لینک بزنید تا وارد شوید.',
        ];
        // A person who cannot get in has no menu to be sent to, so the shop's own handle is the
        // only door there is — as a button rather than a string to copy out of a message.
        $kb = null;
        if ($support !== '') {
            $lines[] = '';
            $lines[] = 'برای دریافت لینک با پشتیبانی در تماس باشید.';
            if ($url = SupportContact::url($tenant)) {
                $kb = InlineKeyboardMarkup::make()->addRow(
                    InlineKeyboardButton::make('🎫 '.SupportContact::label($tenant), url: $url),
                );
            }
        }

        try {
            $bot->sendMessage(text: Ui::screen('🔒 ورود با دعوت', ...$lines), reply_markup: $kb);
        } catch (Throwable) {
        }

        return false;
    }

    /**
     * The shop's required channels this person has not joined — asked, not drawn.
     *
     * Separate from joinedRequiredChannels() so a screen with its own wording (a raffle's «عضو کانال
     * باشید») can ask the same question without being handed the buy screen's join prompt.
     *
     * @return list<string>
     */
    public static function missingChannels(Nutgram $bot, Tenant $tenant): array
    {
        // Public and private alike — RequiredChannels owns both lists and the fail-open rule.
        return array_map(
            fn (array $chat): string => $chat['title'],
            RequiredChannels::missing($bot, $tenant, (int) $bot->userId()),
        );
    }

    /**
     * Is this person in every channel the shop insists on? Draws the join gate if not.
     *
     * The gate itself is OnboardingGate's now — one screen with the rules beside the channels — and
     * the purchase paths ask it directly. This stays for anything that wants the channels alone.
     */
    public static function joinedRequiredChannels(Nutgram $bot, Tenant $tenant): bool
    {
        $missing = RequiredChannels::missing($bot, $tenant, (int) $bot->userId());

        if ($missing === []) {
            return true;
        }

        OnboardingGate::draw($bot, ['rules' => null, 'channels' => $missing], tenant: $tenant);

        return false;
    }

    /**
     * Has this person given the shop a phone number for `$section`? Asks for it if not.
     *
     * The sections and their storage are PhoneGate's («📱 احراز شماره»); this stays as the name the
     * purchase paths have always called. The request keyboard asks Telegram for the contact rather than
     * for typed digits, so the number is the one attached to the account.
     */
    public static function sharedPhone(Nutgram $bot, Tenant $tenant, BotUser $user, string $section = 'buy'): bool
    {
        return PhoneGate::passes($bot, $tenant, $user, $section);
    }
}
