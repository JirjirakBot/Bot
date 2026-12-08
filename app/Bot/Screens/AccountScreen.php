<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Raffle;
use App\Support\CopyButton;
use App\Support\Jalali;
use App\Support\JoinGift;
use App\Support\MainMenuLayout;
use App\Support\Num;
use App\Support\ResellerApplications;
use App\Support\PremiumEmoji;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «👤 حساب کاربری» — who the customer is to this shop, on one screen.
 *
 * The bot had no such screen: the wallet showed a balance, «سرویس‌های من» a list, the invite page a
 * link, and a customer asked for their id by support had nowhere to read it. This gathers the
 * handful of facts a customer is asked about — id, name, balance, how many services, since when —
 * with the doors to what only this screen holds: purchase history, wallet transactions, the invite
 * link, the open raffle and the reseller application.
 *
 * Read-only by design: every change it could offer already has a screen of its own.
 */
class AccountScreen extends BotScreen
{
    public function show(BotContext $context): void
    {
        if (! $this->requireEntry($context, 'menu:account')) {
            return;
        }
        $user = $context->user();
        $tenant = $context->tenant;
        $labels = MainMenuLayout::buttonsFor($tenant);
        $layout = MainMenuLayout::forTenant($tenant);

        $services = Account::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id);
        $total = (clone $services)->count();
        $active = (clone $services)->where('status', 'active')->count();

        $name = trim((string) $user->first_name);
        $lines = [
            Ui::field('🆔', 'آیدی عددی', '<code>'.$user->telegram_id.'</code>'),
            Ui::field('👤', 'نام', $name !== '' ? e(Ui::label($name, 40)) : '—'),
        ];
        if (trim((string) $user->username) !== '') {
            $lines[] = Ui::field('🔗', 'نام کاربری', '@'.e((string) $user->username));
        }
        $lines[] = Ui::field('👛', 'موجودی کیف پول', Ui::toman((int) $user->wallet_balance));
        $lines[] = Ui::field('📦', 'سرویس‌ها', Num::persian((string) $total).($total > 0 ? ' ('.Num::persian((string) $active).' فعال)' : ''));
        $lines[] = Ui::field('📅', 'عضویت از', Jalali::date($user->created_at, '—'));

        $referral = self::referralLink($context, $user, $layout);
        if ($referral !== null) {
            $lines[] = Ui::field('👥', 'دعوت‌شده‌ها', Num::persian((string) BotUser::where('tenant_id', $tenant->id)->where('referrer_id', $user->id)->count()).' نفر');
            $lines[] = '';
            $lines[] = '🔗 لینک دعوت شما:';
            $lines[] = e($referral);
        }

        // What this card is FOR: the history behind the customer's id, and the doors that have no
        // main-menu button of their own. The wallet, «سرویس‌های من» and the mini app are one tap from
        // the main menu already — repeating them here made the screen a second, worse menu.
        $kb = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make('🧾 سوابق خرید', callback_data: 'menu:orders'),
            InlineKeyboardButton::make('📜 تراکنش‌های کیف پول', callback_data: 'wallet:history'),
        );
        if ($referral !== null) {
            CopyButton::addTo($kb, CopyButton::for('📋 کپی لینک دعوت', $referral));
        }
        // A raffle that is taking entries right now — entered with one tap, like the button under its
        // announcement.
        if (($raffle = self::openRaffle((int) $tenant->id)) !== null) {
            $kb->addRow(InlineKeyboardButton::make(
                '🎟 شرکت در قرعه‌کشی: '.Ui::label((string) $raffle->title, 30),
                callback_data: 'rafjoin:'.$raffle->id,
            ));
        }
        // The membership gift, until this customer has taken it (and only while the shop offers it).
        if (JoinGift::offeredTo($tenant, $user)) {
            $kb->addRow(JoinGiftScreen::claimButton());
        }
        // The shop's OFFER of a reseller programme: for an ordinary customer of a top-level shop who
        // has not applied (an approved reseller has their own entry on the main menu).
        if (self::resellerOffered($context, $user)) {
            $kb->addRow(InlineKeyboardButton::make('🤝 درخواست نمایندگی', callback_data: 'reseller:menu'));
        }
        $kb->addRow(InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:main'));

        $context->bot->editMessageText(
            // The shop's own name for the button, escaped for the HTML this card is (premium tags kept).
            text: Ui::screen(PremiumEmoji::escapeAround($labels['account'] ?? MainMenuLayout::BUTTONS['account']), ...$lines),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /** The raffle taking entries now (one at a time per shop), still inside its deadline. */
    private static function openRaffle(int $tenantId): ?Raffle
    {
        return Raffle::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('status', Raffle::OPEN)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->latest('id')->first();
    }

    private function resellerOffered(BotContext $context, BotUser $user): bool
    {
        return $context->tenant->type !== 'reseller'
            && $user->reseller === null
            && ResellerApplications::open($context->tenant)
            && ! $this->guards->isAdmin($context->tenant, (int) $user->telegram_id);
    }

    /**
     * The customer's invite link — only where the shop runs referrals (its «دعوت دوستان» button is
     * on), and only when the bot has a username to build it from.
     */
    private static function referralLink(BotContext $context, BotUser $user, array $layout): ?string
    {
        $handle = ltrim(trim((string) $context->tenant->bot_username), '@');
        if ($handle === '' || ! MainMenuLayout::isVisible($layout, 'invite')) {
            return null;
        }

        return "https://t.me/{$handle}?start={$user->telegram_id}";
    }
}
