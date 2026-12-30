<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\ReferralAlert;
use App\Models\Tenant;
use App\Support\AdminNav;
use App\Support\BotText;
use App\Support\Num;
use App\Support\ReferralGift;
use App\Support\ReferralLinks;
use App\Support\ReferralReceipt;
use App\Support\ReferralRewards;
use App\Support\Ui;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «دعوت دوستان» — everything about the referral programme, in one place.
 *
 * It was in three. The reward TYPE and its amount were on their own screen; the four numbers around
 * it — the flat bonus, the percentage, the signup gift, the minimum purchase — sat among prices and
 * wallet limits on «مقادیر و قیمت‌ها»; and the leaderboard, milestones and contests were behind
 * «باشگاه دعوت» under marketing. A seller setting up referrals had to visit all three and know that
 * they were related, which is not something a screen can tell you when the related things are
 * somewhere else.
 *
 * So this is a hub, and the numbers still live in ShopValues' `setval:` wizard — that is one
 * validated place for «type a number», and duplicating it here would be a second copy of the Persian
 * digit handling and the refuse-a-non-number rule. What moved is the ENTRY POINTS, and the summary:
 * this screen states what a referrer currently gets before offering to change any of it, because the
 * commonest referral mistake is a shop paying a percentage it forgot it had set.
 */
class ReferralAdminScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }

        $b = $context->tenant->branding ?? [];
        $mode = ReferralRewardScreen::modeOf($b);
        $pct = (int) ($b['referral_percent'] ?? 0);
        $recurring = (bool) ($b[ReferralRewards::RECURRING_PERCENT] ?? false);
        $min = (int) ($b['referral_min_purchase'] ?? 0);
        $giftMode = ReferralGift::mode($context->tenant);
        $banner = trim((string) ($b['referral_banner'] ?? ''));
        $customText = trim((string) ($b['texts']['invite'] ?? '')) !== '';

        // Rewards in days or gigabytes, the invitee's gift, the club and the bot's texts are the shop
        // owner's screens: in a reseller's own bot each of these buttons only threw the reseller back to
        // their menu, so they are not drawn there. The percent reward, minimum and banner are theirs.
        $owner = $context->tenant->type !== 'reseller';

        $kb = new InlineKeyboardMarkup;
        if ($owner) {
            // The reward first, because it is the decision the rest qualify.
            $kb->addRow(new InlineKeyboardButton(
                '🎁 پاداش معرف: '.(ReferralRewardScreen::MODES[$mode][0] ?? '—'),
                callback_data: 'admin:refreward',
                style: Ui::PRIMARY,
            ));
        }
        $kb
            ->addRow(
                new InlineKeyboardButton('٪ پاداش درصدی', callback_data: 'setval:referral_percent'),
                new InlineKeyboardButton('🎯 حداقل خرید', callback_data: 'setval:referral_min_purchase'),
            )
            ->addRow(new InlineKeyboardButton(
                '🔁 پاداش درصدی: '.($recurring ? 'هر خرید و تمدید' : 'خرید اول'),
                callback_data: 'refpayfrequency',
            ))
            ->addRow(...array_filter([
                // The invitee's half of the programme. It used to be this row's raw Toman figure —
                // «🎉 هدیه ثبت‌نام» — which is one of its three modes, not the setting itself.
                $owner ? new InlineKeyboardButton('🎁 هدیه کاربر دعوت‌شده', callback_data: 'admin:refgift') : null,
                // «بنر» with a picture on it, and for a long time it asked for TEXT: an admin who sent
                // the banner image they had just designed got «در حال حاضر سفارشی در انتظار رسید
                // ندارید», because a photo with nothing expecting one is a payment receipt. It now
                // opens a screen that holds both halves — see banner().
                new InlineKeyboardButton('🖼 بنر صفحهٔ دعوت', callback_data: 'refbanner'),
            ]))
            // Both texts of the invite screen, from the screen where referrals are configured. The
            // invite TEXT was only reachable through «تغییر متن‌های ربات», so a seller looking for
            // «متن دعوت» found the banner and wrote their whole message into that instead — and the
            // invite text kept printing below it.
            ->addRow(...array_filter([
                $owner ? new InlineKeyboardButton('📝 متن دعوت', callback_data: 'txtedit:bot:invite') : null,
                new InlineKeyboardButton('👁 پیش‌نمایش', callback_data: 'refpreview'),
            ]))
            ->addRow(new InlineKeyboardButton('🏅 کاربران برتر دعوت', callback_data: 'topu:refs'))
            ->addRow(new InlineKeyboardButton(
                '🚨 هشدار دعوت مشکوک'.(($openAlerts = ReferralAlert::where('tenant_id', $context->tenant->id)->where('status', ReferralAlert::OPEN)->count()) > 0 ? ' ('.Num::persian((string) $openAlerts).')' : ''),
                callback_data: 'refalerts',
            ))
            ->addRow(new InlineKeyboardButton(
                (($b[ReferralReceipt::SETTING] ?? false) ? '🟢 ' : '🔴 ').ReferralReceipt::LABEL,
                callback_data: 'refreceipttoggle',
            ));

        $receipt = null;
        try {
            $receipt = ReferralReceipt::preview($context->tenant, $context->user());
        } catch (Throwable $e) {
            report($e);
        }
        if ($receipt !== null) {
            $kb->addRow($receipt['button']);
        }
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:growth'));

        $lines = [
            'هرچه به «دعوت دوستان» مربوط است، همین‌جاست.',
            '',
            Ui::field('🎁', 'پاداش معرف', ReferralRewardScreen::MODES[$mode][0] ?? '—'),
            Ui::field('٪', 'پاداش درصدی', $pct > 0 ? Num::persian((string) $pct).(ReferralRewards::paysRecurringPercent($b) ? '٪ از هر خرید و تمدید' : '٪ از خرید اول') : 'غیرفعال (مبلغ ثابت)'),
            Ui::field('🎯', 'حداقل خرید برای پورسانت', $min > 0 ? Ui::toman($min) : 'بدون حداقل'),
            Ui::field('🎁', 'هدیه کاربر دعوت‌شده', ReferralGift::MODES[$giftMode].' · '.ReferralGiftScreen::summary($context->tenant)),
            Ui::field('🖼', 'بنر صفحهٔ دعوت', self::bannerSummary($context->tenant)),
            Ui::field('📝', 'متن صفحهٔ دعوت', $customText ? '✅ سفارشی' : 'پیش‌فرض'),
            '',
            Ui::field('👥', 'کل دعوت‌های موفق', Num::persian((string) $this->invitedCount($context))),
            '',
            'ℹ️ «پاداش درصدی» اگر روی صفر نباشد، جای مبلغ ثابت را می‌گیرد. پرداخت تکرارشونده برای پاداش درصدیِ کیف پول است.',
        ];

        // Both texts set means the customer sees both, in this order. Said here, once, rather than
        // discovered on a customer's phone.
        if ($banner !== '' && $customText) {
            $lines[] = 'ℹ️ هم بنر و هم متن دعوت پر است؛ کاربر اول بنر و بعد متن را می‌بیند. «👁 پیش‌نمایش» را ببینید.';
        }

        $lines[] = '';
        $lines[] = '<b>'.ReferralReceipt::LABEL.'</b> · '.(($b[ReferralReceipt::SETTING] ?? false) ? 'روشن' : 'خاموش');
        $lines[] = 'بعد از خرید یا تمدید موفق، مشتری می‌تونه لینک دعوت خودش رو از همون رسید برای دوستش بفرسته.';
        $lines[] = '';
        $lines[] = '<b>👁 پیش‌نمایش دعوت زیر رسید</b>';
        $lines[] = $receipt !== null ? e($receipt['text']) : 'فعلاً دعوت زیر رسید قابل نمایش نیست. بخش دعوت، پاداش خرید و نام کاربری ربات را بررسی کنید.';

        $context->bot->editMessageText(
            text: Ui::screen('🫂 دعوت دوستان', ...$lines),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function toggleFrequency(BotContext $context): void
    {
        $this->toggle($context, ReferralRewards::RECURRING_PERCENT);
    }

    public function toggleReceipt(BotContext $context): void
    {
        $this->toggle($context, ReferralReceipt::SETTING);
    }

    private function toggle(BotContext $context, string $key): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }

        DB::transaction(function () use ($context, $key): void {
            $tenant = Tenant::query()->lockForUpdate()->findOrFail($context->tenant->id);
            $branding = $tenant->branding ?? [];
            $branding[$key] = ! ($branding[$key] ?? false);
            $tenant->update(['branding' => $branding]);
        });

        $context->tenant->refresh();
        $this->index($context);
    }

    /**
     * «🖼 بنر صفحهٔ دعوت» — the picture at the top of the invite page, and the words under it.
     *
     * This screen exists because the button that used to be here lied. It read «🖼 بنر» and armed a
     * TEXT step, so an admin who sent the banner image they had just made got «در حال حاضر سفارشی در
     * انتظار رسید ندارید» — the bot's photo handler belongs to the card-receipt queue, and a photo
     * that nothing is waiting for is somebody's payment proof. The image was not rejected; it was
     * filed as a receipt for an order that did not exist.
     *
     * A banner is a picture, an optional line of words, or both, so all three are managed from one
     * place: set or replace the image, delete it, write or clear the caption, and see the result.
     * Each half can be removed on its own — a shop that decides against the image keeps its text.
     */
    public function banner(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }

        $b = $context->tenant->branding ?? [];
        $photo = trim((string) ($b['referral_banner_photo'] ?? ''));
        $text = trim((string) ($b['referral_banner'] ?? ''));

        $kb = new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton(
                $photo !== '' ? '🖼 تغییر عکس بنر' : '🖼 افزودن عکس بنر',
                callback_data: 'refbannerphoto',
                style: Ui::PRIMARY,
            ));

        if ($photo !== '') {
            $kb->addRow(new InlineKeyboardButton('🗑 حذف عکس', callback_data: 'refbannerclear:photo'));
        }

        $kb->addRow(new InlineKeyboardButton(
            $text !== '' ? '📝 ویرایش متن بنر' : '📝 افزودن متن بنر',
            callback_data: 'setval:referral_banner',
        ));

        if ($text !== '') {
            $kb->addRow(new InlineKeyboardButton('🗑 حذف متن بنر', callback_data: 'refbannerclear:text'));
        }

        $kb->addRow(new InlineKeyboardButton('👁 پیش‌نمایش صفحهٔ دعوت', callback_data: 'refpreview'))
            ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:referral'));

        $context->bot->editMessageText(
            text: Ui::screen('🖼 بنر صفحهٔ دعوت',
                'بالای صفحهٔ «دعوت دوستان» نمایش داده می‌شود.',
                '',
                Ui::field('🖼', 'عکس', $photo !== '' ? '✅ دارد' : '— (یک عکس بفرستید)'),
                Ui::field('📝', 'متن', $text !== '' ? '✅ دارد' : '—'),
                '',
                'ℹ️ این عکس و متن، همان پیامی است که کاربر برای دوستانش فوروارد می‌کند؛ لینک دعوتش '
                    .'به‌صورت «@'.($context->tenant->bot_username ?: 'YourBot').'» به انتهای آن اضافه می‌شود.',
                '',
                'ℹ️ توضیح پاداش و تعداد دعوت‌شده‌ها در یک پیام جداگانه زیر آن می‌آید، تا پیام بالا تمیز '
                    .'و قابل‌فوروارد بماند. آن متن را از «📝 متن دعوت دوستان» ویرایش کنید.',
            ),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /** Ask for the image. Answered by a PHOTO, which the middleware has to catch — see BotHandlers. */
    public function askBannerPhoto(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }

        $admin = $context->user();
        $this->wizard->arm($admin, 'refbannerphoto');

        $context->bot->editMessageText(
            text: "🖼 عکس بنر دعوت\n━━━━━━━━━━━━━━\n"
                ."عکس بنر را همین‌جا بفرستید (به‌صورت عکس، نه فایل).\n"
                .'نسبت پهن — مثلاً ۱۰۲۴×۵۱۲ — روی گوشی بهتر دیده می‌شود.',
            reply_markup: $this->cancelRow(true),
        );
        $context->bot->answerCallbackQuery();
    }

    /** The photo arrived. Stored as a Telegram file_id: the image already lives on Telegram. */
    public function saveBannerPhoto(BotContext $context, BotUser $admin, string $fileId): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => null])]);

        $branding = $context->tenant->branding ?? [];
        $branding['referral_banner_photo'] = $fileId;
        $context->tenant->update(['branding' => $branding]);

        $context->bot->sendMessage(
            text: '✅ عکس بنر ذخیره شد.',
            reply_markup: new InlineKeyboardMarkup()
                ->addRow(new InlineKeyboardButton('👁 پیش‌نمایش', callback_data: 'refpreview'))
                ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'refbanner')),
        );
    }

    /** Remove one half of the banner — the image or the words — and stay on the screen. */
    public function clearBanner(BotContext $context, string $half): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }

        // The half arrives in callback data, so it is matched rather than negated: «anything that is
        // not photo» would let a stale or hand-made button clear the text by accident.
        $key = match ($half) {
            'photo' => 'referral_banner_photo',
            'text' => 'referral_banner',
            default => null,
        };
        if ($key === null) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $branding = $context->tenant->branding ?? [];
        $branding[$key] = '';
        $context->tenant->update(['branding' => $branding]);

        $context->bot->answerCallbackQuery(text: $half === 'photo' ? 'عکس بنر حذف شد.' : 'متن بنر حذف شد.');
        $this->banner($context);
    }

    /** What the hub says about the banner in one line: a picture, words, both, or nothing. */
    private static function bannerSummary(Tenant $tenant): string
    {
        $photo = trim((string) ($tenant->branding['referral_banner_photo'] ?? '')) !== '';
        $text = trim((string) ($tenant->branding['referral_banner'] ?? '')) !== '';

        return match (true) {
            $photo && $text => '✅ عکس + متن',
            $photo => '✅ عکس',
            $text => '✅ متن',
            default => '—',
        };
    }

    /**
     * The invite screen exactly as a customer receives it.
     *
     * A seller cannot check this any other way: the invite screen is a customer screen, and an admin
     * pressing «دعوت دوستان» in their own bot sees their OWN link and count, which is fine, but they
     * have to leave the admin panel to get there and cannot compare it against the settings. With
     * two editable texts stacked on one screen, «what does this actually look like» is the question
     * the hub has to be able to answer.
     */
    public function preview(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }

        $tenant = $context->tenant;
        $link = app(ReferralLinks::class)->forUser($tenant, $context->user());
        $body = BotText::get($tenant, 'invite', [
            'reward' => ReferralRewardScreen::rewardForCustomer($tenant),
            'count' => 0,
            'link' => $link ?? '—',
        ]);

        ['card' => $card, 'explain' => $explain] = InviteScreen::messages($tenant, $body, $link);

        $kb = new InlineKeyboardMarkup()
            ->addRow(...array_filter([
                new InlineKeyboardButton('🖼 ویرایش بنر', callback_data: 'refbanner'),
                $tenant->type !== 'reseller' ? new InlineKeyboardButton('📝 ویرایش متن', callback_data: 'txtedit:bot:invite') : null,
            ]))
            ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:referral'));

        // Two messages, because that is what the customer gets — the card they forward and the
        // explanation that stays behind. A preview that merged them would be previewing a screen
        // that no longer exists, which is the failure this button was added to fix.
        $context->bot->editMessageText(
            text: "👁 پیش‌نمایش صفحهٔ دعوت\n━━━━━━━━━━━━━━\n"
                .'کاربر بعد از زدن «دعوت دوستان» دقیقاً این دو پیام را می‌گیرد 👇',
            reply_markup: new InlineKeyboardMarkup()->addRow(
                new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:referral'),
            ),
        );

        // 1) the forwardable card, exactly as the customer receives it — photo included, because a
        // preview that leaves out the picture is not a preview.
        try {
            if (($photo = InviteScreen::photo($tenant)) !== null && mb_strlen(strip_tags($card)) <= 1024) {
                $context->bot->sendPhoto(photo: $photo, caption: $card, parse_mode: 'HTML');
            } else {
                if ($photo !== null) {
                    $context->bot->sendPhoto(photo: $photo);
                }
                $context->bot->sendMessage(text: $card, parse_mode: 'HTML');
            }
        } catch (Throwable $e) {
            report($e);
            // The words are still worth showing when the image will not send.
            $context->bot->sendMessage(text: $card, parse_mode: 'HTML');
        }

        // 2) the explanation, with the same buttons the customer sees under it.
        $context->bot->sendMessage(text: $explain, reply_markup: $kb);

        $context->bot->answerCallbackQuery();
    }

    /**
     * How many customers arrived on somebody's link.
     *
     * On the screen because it is the one number that says whether any of the settings above are
     * doing anything — a shop with a generous reward and no referrals has a link nobody is sharing,
     * which is a different problem from a reward that is too small.
     */
    private function invitedCount(BotContext $context): int
    {
        return BotUser::where('tenant_id', $context->tenant->id)->whereNotNull('referrer_id')->count();
    }
}
