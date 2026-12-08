<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Support\MiniApp;
use App\Support\MiniAppBackground;
use App\Support\Num;
use App\Support\SecretScrubber;
use App\Support\Ui;
use Illuminate\Support\Facades\Http;
use SergiX44\Nutgram\Telegram\Types\Internal\InputFile;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «🖼 عکس پس‌زمینه مینی‌اپ» — set, preview, replace or remove the picture behind the mini app.
 *
 * Reached from ⚙️ تنظیمات ← 🎨 رنگ/پالت. The upload is a PHOTO, which no text step can receive, so it
 * is armed here (`mbgphoto`) and caught by the BotHandlers middleware before the card-receipt queue
 * can file it as somebody's payment proof — the same arrangement as «🖼 عکس خوش‌آمد».
 *
 * The picture belongs to THIS bot's tenant row. A reseller's own bot has its own, and nothing the
 * parent shop does touches it (see MiniAppBackground).
 */
class MiniAppBackgroundScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $size = MiniAppBackground::size($context->tenant);
        $has = $size !== null;

        $kb = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(
            $has ? '🖼 تغییر عکس' : '➕ افزودن عکس',
            callback_data: 'mbgset',
            style: Ui::PRIMARY,
        ));
        if ($has) {
            $kb->addRow(
                InlineKeyboardButton::make('👁 پیش‌نمایش', callback_data: 'mbgview'),
                InlineKeyboardButton::make('🗑 حذف عکس', callback_data: 'mbgclearask', style: Ui::DESTRUCTIVE),
            );
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:palette'));

        $lines = [
            'عکسی که پشت صفحه‌های مینی‌اپ نمایش داده می‌شود؛ روی آن یک لایهٔ روشن می‌نشیند تا نوشته‌ها خوانا بمانند.',
            '',
            Ui::field('🖼', 'عکس', $has ? '✅ دارد ('.Num::persian((string) max(1, (int) round($size / 1024))).' کیلوبایت)' : '— (ندارد؛ پس‌زمینهٔ ساده)'),
            '',
            'ℹ️ عکس را به‌صورت «عکس» بفرستید (نه فایل). ربات آن را بهینه می‌کند: بزرگ‌ترین ضلع تا '
                .Num::persian((string) MiniAppBackground::MAX_EDGE).' پیکسل و حجم حدود '
                .Num::persian((string) (MiniAppBackground::MAX_BYTES / 1024)).' کیلوبایت.',
            'ℹ️ تصویر ساده و کم‌جزئیات بهتر از تصویر شلوغ است. مینی‌اپ تلگرام عکس‌های قبلی را نگه می‌دارد؛ تغییر عکس پس از بستن و بازکردن دوبارهٔ مینی‌اپ دیده می‌شود.',
        ];
        if (! MiniApp::offered($context->tenant)) {
            $lines[] = '';
            $lines[] = '⚠️ مینی‌اپ فعلاً برای مشتری‌ها خاموش است؛ عکس ذخیره می‌شود ولی تا روشن‌شدنش دیده نمی‌شود.';
        }

        $context->bot->editMessageText(text: Ui::screen('🖼 عکس پس‌زمینه مینی‌اپ', ...$lines), reply_markup: $kb, parse_mode: 'HTML');
        $context->bot->answerCallbackQuery();
    }

    /** Ask for the photo (one cancelable step). */
    public function askPhoto(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $this->wizard->arm($context->user(), 'mbgphoto');
        $context->bot->editMessageText(
            text: "🖼 عکس پس‌زمینه\n".Ui::RULE."\nعکس را همین‌جا بفرستید (به‌صورت عکس، نه فایل).\nاگر عکسی از قبل باشد، با این جایگزین می‌شود.",
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    /** Words instead of a picture: said, and left armed. */
    public function text(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, 'settings')) {
            return;
        }

        $this->reask($context, $admin, 'mbgphoto', '❌ این مرحله عکس می‌خواهد. عکس را بفرستید (نه متن و نه فایل)، یا «❌ لغو» را بزنید.');
    }

    /** The photo arrived: download the largest size, bound it, keep it. */
    public function save(BotContext $context, BotUser $admin, string $fileId): void
    {
        if (! $this->answeredByOwner($context, $admin, 'settings')) {
            return;
        }

        $refusal = null;
        $bytes = null;
        try {
            $url = $context->bot->getFile($fileId)?->url();
            if ($url) {
                $response = Http::timeout(30)->get($url);
                $bytes = $response->successful() ? $response->body() : null;
            }
        } catch (Throwable $e) {
            // The URL (and so the message) carries the bot token: scrubbed before it is reported.
            report(new \RuntimeException('Mini-app background download failed: '.SecretScrubber::scrub($e->getMessage())));
        }

        if ($bytes === null || $bytes === '') {
            $refusal = 'دانلود عکس از تلگرام ممکن نشد. دوباره بفرستید.';
        } else {
            $refusal = MiniAppBackground::store($context->tenant, $bytes);
        }

        if ($refusal !== null) {
            $this->reask($context, $admin, 'mbgphoto', '❌ '.$refusal);

            return;
        }

        $this->wizard->disarm($admin);
        AuditLog::record($context->tenant->id, 'miniapp.background_set', (int) $admin->telegram_id, $context->tenant);

        $context->bot->sendMessage(
            text: '✅ عکس پس‌زمینه ذخیره شد. مینی‌اپ را ببندید و دوباره باز کنید تا ببینید.',
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('👁 پیش‌نمایش', callback_data: 'mbgview'))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'mbg')),
        );
    }

    public function view(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $path = MiniAppBackground::absolutePath($context->tenant);
        if ($path === null) {
            $context->bot->answerCallbackQuery(text: 'عکسی تنظیم نشده است.', show_alert: true);

            return;
        }

        try {
            $context->bot->sendPhoto(
                photo: InputFile::make(fopen($path, 'rb'), 'background.jpg'),
                caption: 'این همان عکسی است که پشت مینی‌اپ می‌نشیند (بدون لایهٔ روشن روی آن).',
                reply_markup: $this->backTo('mbg', '🔙 بازگشت'),
            );
            $context->bot->answerCallbackQuery();
        } catch (Throwable $e) {
            report($e);
            $context->bot->answerCallbackQuery(text: 'نمایش عکس ممکن نشد.', show_alert: true);
        }
    }

    /** Two taps: nobody removes a picture by a stray touch. */
    public function confirmClear(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen('🗑 حذف عکس پس‌زمینه', 'عکس حذف می‌شود و مینی‌اپ به پس‌زمینهٔ ساده برمی‌گردد. مطمئنید؟'),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('🗑 بله، حذف شود', callback_data: 'mbgclear', style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'mbg')),
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function clear(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        MiniAppBackground::clear($context->tenant);
        AuditLog::record($context->tenant->id, 'miniapp.background_cleared', (int) $context->bot->userId(), $context->tenant);
        $context->bot->answerCallbackQuery(text: 'عکس حذف شد.');
        $this->index($context);
    }
}
