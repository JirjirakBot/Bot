<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\AdminNotifier;
use App\Support\BotText;
use App\Support\CopyButton;
use App\Support\Jalali;
use App\Support\NoticeAction;
use App\Support\Num;
use App\Support\ReferralLinks;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * The referral link a customer shares, and what happens when somebody follows it.
 *
 * The link carries the referrer in its deep-link payload, so the attribution is made at /start
 * before the new customer has done anything — attributing at first PURCHASE instead would lose every
 * referral that took a few days to convert, which is most of them.
 *
 * The bonus is paid to the referrer and announced to them, because a referral programme nobody is
 * told about is a referral programme nobody repeats.
 */
class InviteScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireEntry($context, 'menu:invite')) {
            return;
        }
        $user = $context->user();
        $tenant = $context->tenant;
        $handle = trim((string) $tenant->bot_username);
        $link = app(ReferralLinks::class)->forUser($tenant, $user);
        $count = BotUser::where('tenant_id', $tenant->id)->where('referrer_id', $user->id)->count();
        // Whatever this shop actually pays — free days, gift traffic, a free service, or cash. Built
        // here from two branding keys, it only ever knew the last of those; see
        // ReferralRewardScreen::rewardForCustomer().
        $rewardText = ReferralRewardScreen::rewardForCustomer($tenant);

        $body = BotText::get($tenant, 'invite', [
            'reward' => $rewardText,
            'count' => $count,
            'link' => $link ?? '—',
        ]);

        $kb = InlineKeyboardMarkup::make();
        // Sharing the invite link is the entire action on this screen, so lead with copying it.
        CopyButton::addTo($kb, CopyButton::for('📋 کپی لینک دعوت', $link));
        $kb->addRow(InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:main'));

        // The card first, then the explanation — and the buttons only on the second one, because an
        // inline keyboard does not survive a forward and the card is the message being forwarded.
        $this->sendCard($context, self::shareCard($tenant, $handle, $link));
        // The personal link spelled out as well, for the customer who wants to paste it somewhere a
        // forward cannot reach (a status, another messenger). The copy button carries the same.
        $context->bot->sendMessage(
            text: self::explain($body, $link !== null)."\n\n".implode("\n", self::terms($tenant))
                .($link !== null ? "\n\n🔗 لینک دعوت شخصی شما:\n{$link}" : ''),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * The message the customer forwards, and the reason this screen is two messages.
     *
     * A referral link is only worth having if it gets SENT, and what a customer will actually send
     * is a message that already looks like an advertisement — not a bare URL they have to write
     * something around. So the seller writes the advertisement once (بنر) and the bot finishes it
     * with the one thing only it knows: the customer's own link.
     *
     * ── Why the link is the bot's @username and not the URL ─────────────────────────────────
     *
     * `https://t.me/Bot?start=123456789` shown in full is a worse advertisement (it reads as
     * spam) and a fragile one: the payload on the end is the entire attribution, and a customer
     * retyping the link, trimming it to look tidier, or a client wrapping it, drops the `?start=`
     * and the referral silently stops paying. As `<a href>` behind the handle the payload cannot be
     * edited by accident and the message reads like something a person would forward.
     *
     * The keyboard is deliberately absent: Telegram strips an inline keyboard on forward, so a card
     * carrying one would arrive at the friend with a dead space where the buttons were.
     */
    public static function shareCard(Tenant $tenant, string $botUsername, ?string $link): string
    {
        $banner = trim((string) ($tenant->branding['referral_banner'] ?? ''));

        // A shop that has not written one still gets a forwardable message rather than a naked
        // handle — the seller can replace it from «🖼 بنر صفحهٔ دعوت» whenever they like.
        if ($banner === '') {
            $banner = "🌐 اینترنت پرسرعت و بدون قطعی\n"
                .'برای دریافت اشتراک، از ربات زیر شروع کنید:';
        }

        // HTML from here down, so the seller's own text is escaped: it is free text, and Telegram
        // REJECTS a malformed message outright — one «<» in a banner would take the whole card down.
        $card = e($banner);

        if ($link !== null && $botUsername !== '') {
            $card .= "\n\n".'<a href="'.e($link).'">@'.e($botUsername).'</a>';
        }

        return $card;
    }

    /**
     * Does this shop pay anything for an invited friend's purchase — cash, a percentage or a service gift?
     *
     * Every sentence that promises a reward to the customer asks this first, so a shop with the
     * reward set to zero is never described as paying one.
     */
    public static function paysReward(Tenant $tenant): bool
    {
        $t = ReferralRewardScreen::purchaseRewardTerms($tenant);

        return $t['percent'] > 0 || $t['flat'] > 0 || $t['service'] !== null;
    }

    /**
     * What qualifies and where the reward lands — read from the same settings OrderService::
     * rewardReferrer() pays by, so the screen cannot promise a rule the payout does not follow.
     *
     * The default invite text used to say «به کیف پول شما اضافه می‌شود» whatever the shop paid in;
     * a shop rewarding free days or traffic was telling customers about money that never arrived.
     * These lines are the facts, appended whatever text the seller wrote above them.
     *
     * @return list<string>
     */
    public static function terms(Tenant $tenant): array
    {
        $t = ReferralRewardScreen::purchaseRewardTerms($tenant);
        $cashFloor = $t['percent'] > 0 || $t['flat'] > 0;

        $which = $t['recurring'] ? 'هر خرید و تمدید پولی دوست‌تان' : 'اولین خرید پولی دوست‌تان';
        $lines = ['📌 شرایط پاداش'];
        $lines[] = '• '.$which
            .($t['minimum'] > 0 ? ' از '.Ui::toman($t['minimum']).' به بالا' : '')
            .' حساب می‌شود؛ تست رایگان و خرید با کد صددرصد حساب نمی‌شود.';
        if (! $t['recurring']) {
            $lines[] = '• برای هر دوست فقط یک بار پاداش می‌گیرید.';
        }

        // With nothing configured (no cash, no percentage, no service gift) the payout is not a thing
        // the shop does, so no line promises where it lands.
        $payout = match (true) {
            $t['service'] !== null && $t['mode'] === 'config' => 'سرویس هدیه برای خودتان ساخته و در «📦 سرویس‌های من» تحویل می‌شود.',
            $t['service'] !== null => 'هدیه به سرویس فعال شما اضافه می‌شود'
                .($cashFloor ? '؛ اگر سرویس فعالی نداشته باشید، معادل نقدی‌اش به کیف پول‌تان می‌آید.' : '.'),
            $cashFloor => 'پاداش به کیف پول همین ربات واریز می‌شود و با آن می‌توانید سرویس بخرید یا تمدید کنید.',
            default => null,
        };
        if ($payout !== null) {
            $lines[] = '• '.$payout;
        }

        return $lines;
    }

    /**
     * The second message: what the reward is, and the one instruction the card cannot carry.
     *
     * «Forward it unchanged» has to be said, because the whole mechanism is invisible — the link is
     * inside the handle, so a customer who helpfully retypes «@MyBot» instead of forwarding sends a
     * message that works perfectly and pays them nothing.
     */
    private static function explain(string $body, bool $hasLink): string
    {
        if (! $hasLink) {
            return $body;
        }

        return $body."\n\n"
            ."⬆️ پیام بالا را همان‌طور که هست برای دوستانتان فوروارد کنید.\n"
            .'⚠️ لینک دعوت شما داخل همان آدرس قرار دارد — چیزی را تغییر ندهید، وگرنه دعوت به نام شما ثبت نمی‌شود.';
    }

    /**
     * Put the card on screen: as a photo when the shop has a banner image, otherwise in place of the
     * menu message the customer just tapped.
     *
     * Editing rather than sending, in the no-photo case, is what keeps «دعوت دوستان» from stacking a
     * third message onto the chat every time it is opened.
     */
    private function sendCard(BotContext $context, string $card): void
    {
        $photo = self::photo($context->tenant);

        if ($photo === null) {
            $context->bot->editMessageText(text: $card, parse_mode: 'HTML');

            return;
        }

        if (! $this->sendWithBanner($context, $card)) {
            // The image is gone or refused. The card still has to arrive, so it arrives as text.
            $context->bot->editMessageText(text: $card, parse_mode: 'HTML');
        }
    }

    /**
     * The card as one photo message, or false if Telegram would not have it.
     *
     * A caption is capped at 1024 characters and the banner text is seller-written, so a long one
     * would fail the send outright — the card lost for the sake of a picture. In that case the photo
     * goes first and the card follows as its own message, which is worse-looking and still complete
     * and still forwardable. False means «I could not do this at all»: the caller falls back to text.
     *
     * No keyboard, on purpose. This is the message the customer forwards, and Telegram strips an
     * inline keyboard on forward — see shareCard().
     */
    private function sendWithBanner(BotContext $context, string $card): bool
    {
        $photo = self::photo($context->tenant);
        if ($photo === null) {
            return false;
        }

        try {
            if (mb_strlen(strip_tags($card)) <= self::CAPTION_LIMIT) {
                $context->bot->sendPhoto(photo: $photo, caption: $card, parse_mode: 'HTML');
            } else {
                $context->bot->sendPhoto(photo: $photo);
                $context->bot->sendMessage(text: $card, parse_mode: 'HTML');
            }
        } catch (Throwable $e) {
            // A file_id Telegram has forgotten, or an image it now refuses. The referral programme
            // is not worth losing over its decoration.
            report($e);

            return false;
        }

        try {
            if (($messageId = $context->bot->messageId()) !== null) {
                $context->bot->deleteMessage($context->bot->chatId(), (int) $messageId);
            }
        } catch (Throwable) {
            // Older than 48 hours, so Telegram will not delete it. The new screen is already sent.
        }

        return true;
    }

    /** Telegram's cap on a photo caption. Past it, the text has to travel as its own message. */
    private const CAPTION_LIMIT = 1024;

    /** The banner image a seller uploaded, as the file_id Telegram gave us — null when unset. */
    public static function photo(Tenant $tenant): ?string
    {
        $photo = trim((string) ($tenant->branding['referral_banner_photo'] ?? ''));

        return $photo !== '' ? $photo : null;
    }

    /**
     * The two messages «دعوت دوستان» produces, so the admin preview can show exactly them.
     *
     * This used to be `assemble()`, which glued the banner and the invite text into one string —
     * and the seller could only discover what that looked like from a customer's phone: «داخل متن
     * دعوت دوستان همون ۵ خط بالا رو میذارم ولی وقتی کاربر دکمه رو میزنه کلی جزئیات اضافی زیرش میاد».
     *
     * They are no longer one screen, because the two texts now have genuinely different jobs: the
     * banner is the advertisement the customer FORWARDS, and the invite text is the explanation that
     * stays with them. Keeping the preview honest about that is the whole point of it existing.
     *
     * @return array{card:string, explain:string} `card` is HTML, `explain` is plain text
     */
    public static function messages(Tenant $tenant, string $body, ?string $link): array
    {
        return [
            'card' => self::shareCard($tenant, trim((string) $tenant->bot_username), $link),
            'explain' => self::explain($body, $link !== null),
        ];
    }

    /**
     * Notify the tenant admins that a new customer joined the bot.
     *
     * ── Why it says where they came from, and why that took a move ───────────────────────────
     *
     * This was four lines — name, id, running total — and the running total was the only one of the
     * three a seller could not already see by tapping the person. What they actually want to know
     * the moment somebody arrives is WHERE FROM: a referral pays a reward, and «direct» means the
     * shop's own channel is working. That was already recorded on the row (`referrer_id`) but could
     * not appear here, because `announce()` fired from `user()` — the first line of `start()` — while
     * the referral branch runs further down. BotHandlers::start() now flushes it at the end of the
     * update instead.
     *
     * HTML, and every interpolated value escaped: a Telegram display name containing `<` is common
     * enough (people put tags and emoticons in them) and Telegram REJECTS malformed markup — so
     * without `e()` the one message announcing a new customer would silently fail for exactly the
     * customers with unusual names, which is a bug that reports itself as «notifications stopped».
     */
    public function announce(BotContext $context, BotUser $user): void
    {
        if (! $context->tenant->switch('join_notify', true)) {
            return;
        }

        $user = $user->fresh() ?? $user;
        $tenant = $context->tenant;

        $who = [
            '🆔 آیدی: <code>'.(int) $user->telegram_id.'</code>',
            '👤 اسم: '.e(Ui::label((string) ($user->first_name ?? '')) ?: '—'),
            '⚡️ نام کاربری: '.($user->username ? '@'.e(Ui::label((string) $user->username, 40)) : '—'),
        ];
        // Only when it is NOT the shop's own language: on a Persian shop every row would otherwise
        // read «fa», and the line is worth having precisely for the customer who will need support
        // in something else.
        if (($lang = strtolower(trim((string) $user->language))) !== '' && $lang !== strtolower((string) ($tenant->locale ?? 'fa'))) {
            $who[] = '🌐 زبان تلگرام: '.e(mb_substr($lang, 0, 8));
        }

        $source = $this->joinSource($user);

        $today = BotUser::where('tenant_id', $tenant->id)
            ->where('created_at', '>=', now()->startOfDay())
            ->count();
        $total = BotUser::where('tenant_id', $tenant->id)->count();

        $counts = [
            '🆕 امروز: '.Num::persian((string) $today),
            '👥 مجموع کاربران: '.Num::persian(number_format($total)),
        ];

        $quote = fn (string $title, array $lines) => '<blockquote><b>'.$title.'</b>'."\n".implode("\n", $lines).'</blockquote>';

        $text = implode("\n\n", [
            '<b>🆕 | کاربر تازه وارد شد</b>',
            $quote('👥 مشخصات کاربر', $who),
            $quote('📍 از کجا آمد', $source),
            $quote('📈 آمار عضویت', $counts),
            '🗓 '.Jalali::dateTime($user->created_at),
        ]);

        // Buttons, because «a new customer arrived» with no way to act on it is a line in a log. The
        // profile is where every action lives (credit, group, note, block); «ارسال پیام» is the one
        // an admin reaches for immediately, so it gets its own tap rather than two.
        //
        // Through NoticeAction, which is the whole difference between a button on a screen and a
        // button on a RECORD. Wired straight to `auser:`/`ausmsg:` these opened the profile with
        // editMessageText — over the top of this notification — so the arrival, the referrer and the
        // customer's id were replaced by a screen and could not be got back: «پیام ورود کاربر جدید
        // تبدیل به منو ربات میشه».
        $kb = InlineKeyboardMarkup::make()->addRow(
            NoticeAction::button('👤 پروندهٔ کاربر', "auser:{$user->id}"),
            NoticeAction::button('✉️ ارسال پیام', "ausmsg:{$user->id}"),
        );

        // «کاربران جدید», not «فروش‌ها». A join is not a sale, and filing it under one meant a shop
        // that had split its notifications into topics found arrivals in the middle of its purchase
        // feed. The stream borrows the sales channel while it has none of its own, so nothing moves
        // for a shop that does not want it split.
        AdminNotifier::sendHtml($tenant, $text, $kb, 'members');
    }

    /**
     * «از کجا آمد» — the attribution lines, as HTML-safe strings.
     *
     * @return list<string>
     */
    private function joinSource(BotUser $user): array
    {
        $lines = [];

        if ($referrer = $user->referrer) {
            $name = Ui::label((string) ($referrer->first_name ?? '')) ?: '—';
            $lines[] = '🎯 معرف: '.e($name)
                .($referrer->username ? ' (@'.e(Ui::label((string) $referrer->username, 40)).')' : '')
                .' · <code>'.(int) $referrer->telegram_id.'</code>';
        }

        // Said out loud rather than left blank. «No referral» is a real answer — the
        // shop's own channel or a search — and an empty section reads as missing data.
        return $lines !== [] ? $lines : ['🚶 ورود مستقیم (بدون معرف)'];
    }
}
