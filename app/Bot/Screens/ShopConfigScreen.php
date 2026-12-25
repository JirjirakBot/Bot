<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Order;
use App\Models\Payment;
use App\Support\AdminNav;
use App\Support\ClientApps;
use App\Support\CopyButton;
use App\Support\CsvExporter;
use App\Support\Jalali;
use App\Support\MiniApp;
use App\Support\MiniAppPalette;
use App\Support\OrderKind;
use App\Support\PublicUrl;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Internal\InputFile;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * The shop describing itself: its data as a spreadsheet, the mini-app's colour, the apps a customer
 * is offered a one-tap install for.
 *
 * It used to draw two hubs as well — «تنظیمات» and «مالی و آمار» — assembled by hand here while five
 * more were assembled by hand elsewhere. Both are Kernel\AdminMap rows now, drawn by
 * AdminHubScreen::hub(), and what is left in this file is the three screens that do something.
 *
 * ── The export is bounded, deliberately ─────────────────────────────────────────────────────
 *
 * EXPORT_LIMIT caps what one export returns. A shop with 40 000 customers asking for «all users» as a
 * Telegram document is a request that ends in a timeout, a half-written file, or a message the API
 * refuses — and none of those tell the operator what went wrong. A stated ceiling does.
 */
class ShopConfigScreen extends BotScreen
{
    /** How many rows a bot-delivered CSV carries. Bounded so the document stays sendable. */
    protected const EXPORT_LIMIT = 5000;

    /** @var array<string, string> payments.status as the exported sheet says it */
    private const PAYMENT_STATES = ['pending' => 'در انتظار', 'confirmed' => 'تأییدشده', 'rejected' => 'ردشده', 'failed' => 'ناموفق', 'expired' => 'منقضی', 'refunded' => 'بازگشتی'];

    /**
     * Send the tenant's orders/payments as a CSV document (📥 خروجی).
     *
     * CsvExporter already existed but was wired only into the Filament admin, so a seller who runs
     * their shop from Telegram — most of them — had no way to get their own data out for
     * accounting. Same builder, same UTF-8 BOM (so Excel renders Persian), delivered as a file.
     */
    public function export(BotContext $context, string $kind): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }

        $stamp = now()->format('Ymd-Hi');

        if ($kind === 'payments') {
            $headers = ['شناسه', 'کد پیگیری', 'تاریخ شمسی', 'ساعت و تاریخ میلادی', 'روش پرداخت', 'مبلغ (تومان)', 'کارمزد مشتری', 'کارمزد درگاه', 'وضعیت', 'تاریخ تأیید', 'نام مشتری', 'آیدی عددی', 'کد رهگیری پرداخت'];
            $rows = Payment::where('tenant_id', $context->tenant->id)->with('order.botUser')->latest('id')
                ->limit(self::EXPORT_LIMIT)->get()
                ->map(fn (Payment $p) => [
                    $p->id,
                    $p->order?->tracking_number,
                    Jalali::date($p->created_at),
                    $p->created_at?->toDateTimeString(),
                    Payment::railLabel($p->rail, (string) $p->rail),
                    (int) $p->amount,
                    (int) $p->surcharge_amount,
                    $p->fee_amount,
                    self::PAYMENT_STATES[$p->status] ?? $p->status,
                    $p->confirmed_at ? Jalali::dateTime($p->confirmed_at) : '',
                    $p->order?->botUser?->first_name,
                    $p->order?->botUser?->telegram_id,
                    $p->txid ?: $p->external_ref,
                ]);
            $file = "payments-{$context->tenant->slug}-{$stamp}.csv";
        } else {
            $headers = ['شناسه', 'کد پیگیری', 'تاریخ شمسی', 'ساعت و تاریخ میلادی', 'نوع', 'وضعیت', 'مبلغ (تومان)', 'بازپرداخت (تومان)', 'تاریخ بازپرداخت', 'کد تخفیف', 'محصول', 'نام مشتری', 'آیدی عددی'];
            $rows = Order::where('tenant_id', $context->tenant->id)->with(['plan', 'botUser'])->latest('id')
                ->limit(self::EXPORT_LIMIT)->get()
                ->map(fn (Order $o) => [
                    $o->id,
                    $o->tracking_number,
                    Jalali::date($o->created_at),
                    $o->created_at?->toDateTimeString(),
                    OrderKind::label(OrderKind::of($o)),
                    Ui::orderStatus((string) $o->status),
                    (int) $o->amount,
                    $o->status === 'refunded' ? $o->refundedAmount() : '',
                    $o->refunded_at ? Jalali::date($o->refunded_at) : '',
                    $o->discount_code,
                    $o->plan?->name,
                    $o->botUser?->first_name,
                    $o->botUser?->telegram_id,
                ]);
            $file = "orders-{$context->tenant->slug}-{$stamp}.csv";
        }

        if ($rows->isEmpty()) {
            $context->bot->answerCallbackQuery(text: 'داده‌ای برای خروجی گرفتن وجود ندارد.', show_alert: true);

            return;
        }

        // BOM first, exactly as the web download does, or Excel mangles every Persian column.
        $csv = "\xEF\xBB\xBF".CsvExporter::build($headers, $rows);

        try {
            $stream = fopen('php://temp', 'r+');
            fwrite($stream, $csv);
            rewind($stream);
            $context->bot->sendDocument(
                document: InputFile::make($stream, $file),
                caption: '📤 خروجی '.($kind === 'payments' ? 'پرداخت‌ها' : 'سفارش‌ها')
                    .' · '.Jalali::digits((string) $rows->count()).' ردیف'
                    .($rows->count() >= self::EXPORT_LIMIT
                        ? "\n⚠️ فقط ".Jalali::digits((string) self::EXPORT_LIMIT).' ردیف اخیر'
                        : ''),
                chat_id: $context->bot->userId(),
            );
            $context->bot->answerCallbackQuery(text: 'خروجی ارسال شد ✅');
        } catch (Throwable $e) {
            report($e);
            $context->bot->answerCallbackQuery(text: 'ارسال خروجی ناموفق بود.', show_alert: true);
        }
    }

    /** Pick a ready-made colour palette (MiniAppPalette). */
    public function palette(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $current = MiniAppPalette::currentKey($context->tenant->branding ?? []);
        $kb = new InlineKeyboardMarkup;
        $row = [];
        foreach (MiniAppPalette::PALETTES as $key => $p) {
            $mark = $key === $current ? '✅ ' : '';
            $row[] = new InlineKeyboardButton($mark.'🎨 '.$p['name'], callback_data: "mpal:{$key}");
            if (count($row) === 2) {
                $kb->addRow(...$row);
                $row = [];
            }
        }
        if ($row) {
            $kb->addRow(...$row);
        }
        $kb->addRow(new InlineKeyboardButton('🖼 عکس پس‌زمینه مینی‌اپ', callback_data: 'mbg'));
        $kb->addRow(new InlineKeyboardButton('🔗 لینک مینی‌اپ برای منو و BotFather', callback_data: 'admin:miniapplink'));
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:config'));

        $now = $current ? MiniAppPalette::PALETTES[$current]['name'] : 'پیش‌فرض';
        $context->bot->editMessageText(
            text: "🎨 ظاهر مینی‌اپ\n━━━━━━━━━━━━━━\nرنگ اصلی مینی‌اپ شما از پالت انتخابی گرفته می‌شود.\nپالت فعلی: {$now}\n\nیکی را انتخاب کنید:",
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * «🔗 لینک مینی‌اپ» — the exact Web App address, for a seller who wants it in BotFather.
     *
     * Sellers asked for «the link to give BotFather so the mini app shows in the main menu». The bot
     * already sets its own menu button to this address (BotMenuButton) whenever «🚀 مینی‌اپ» is on, so
     * nothing has to be pasted anywhere — and a hand-set one is written over the next time the bot sets
     * it. Said here with the address itself, so the question has an answer the seller can see.
     */
    public function miniAppLink(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $tenant = $context->tenant;
        $url = MiniApp::url($tenant);
        $kb = new InlineKeyboardMarkup;

        if ($url === null) {
            $lines = MiniApp::adminUrl($tenant) === null
                // No public HTTPS address: Telegram will not load a Web App from anything else.
                ? ['این سرور هنوز آدرس عمومی HTTPS ندارد و تلگرام مینی‌اپ را بدون آن باز نمی‌کند. با پشتیبانی جیرجیرک هماهنگ کنید.']
                : ['مینی‌اپ الان برای مشتری‌ها خاموش است، پس لینکی برای دادن ندارد.', '', 'در «📐 چیدمان منوی کاربر» روی «🚀 مینی‌اپ» بزنید و «مینی‌اپ برای مشتری‌ها» را روشن کنید تا لینک همین‌جا بیاید.'];
            $kb->addRow(new InlineKeyboardButton('📐 چیدمان منوی کاربر', callback_data: 'admin:menulayout'));
        } else {
            $lines = [
                'آدرس مینی‌اپ فروشگاه شما:',
                '<code>'.e($url).'</code>',
                '',
                '✅ تا وقتی دکمهٔ «🚀 مینی‌اپ» در چیدمان منو روشن است، ربات خودش دکمهٔ منوی کنار کادر پیام را روی همین آدرس می‌گذارد؛ لازم نیست کاری بکنید.',
                '',
                'اگر می‌خواهید در BotFather هم ثبتش کنید:',
                '۱. در @BotFather دستور /mybots را بزنید و ربات فروشگاه را انتخاب کنید.',
                '۲. برای دکمهٔ منو: Bot Settings ← Menu Button ← Configure menu button، بعد همین آدرس و یک نام کوتاه.',
                '۳. برای دکمهٔ «Open App» در پروفایل ربات: Bot Settings ← Configure Mini App ← Enable Mini App، بعد همین آدرس.',
                '',
                'ℹ️ دکمهٔ منو را ربات هر بار که دوباره راه‌اندازی می‌شود روی همین آدرس می‌گذارد؛ تنظیم دستی آن جایگزین می‌شود.',
            ];
            CopyButton::addTo($kb, CopyButton::for('📋 کپی لینک مینی‌اپ', $url));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:palette'));

        $context->bot->editMessageText(text: Ui::screen('🔗 لینک مینی‌اپ', ...$lines), reply_markup: $kb, parse_mode: 'HTML');
        $context->bot->answerCallbackQuery();
    }

    public function setPalette(BotContext $context, string $key): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        if (! isset(MiniAppPalette::PALETTES[$key])) {
            $context->bot->answerCallbackQuery(text: 'پالت نامعتبر.', show_alert: true);

            return;
        }
        $context->tenant->update(['branding' => array_merge($context->tenant->branding ?? [], ['miniapp_palette' => $key])]);
        $context->tenant->refresh();
        $context->bot->answerCallbackQuery(text: 'پالت «'.MiniAppPalette::PALETTES[$key]['name'].'» انتخاب شد ✅');
        $this->palette($context);
    }

    /**
     * Which client apps get a one-tap install button under a delivered subscription.
     *
     * A toggle list rather than an add/delete collection because the registry is fixed in code
     * (each entry needs a URL scheme we have implemented) — there is nothing for a seller to add.
     */
    public function apps(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $enabled = ClientApps::enabled($context->tenant);
        $kb = new InlineKeyboardMarkup;
        foreach (ClientApps::APPS as $key => [$label, $platforms]) {
            $mark = in_array($key, $enabled, true) ? '🟢' : '🔴';
            $kb->addRow(new InlineKeyboardButton("{$mark} {$label} — {$platforms}", callback_data: "iapp:{$key}"));
        }
        // Under «🖥 سرورها و پلن‌ها» now: the apps are where a VPN config goes.
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:vpn'));

        $lines = [
            '📲 نصب با یک لمس',
            '━━━━━━━━━━━━━━',
            'زیر لینک اشتراک، برای هر برنامهٔ روشن یک دکمه نمایش داده می‌شود؛',
            'کاربر می‌زند و سرویس مستقیم داخل برنامه اضافه می‌شود.',
            '',
            'پیشنهاد: فقط ۳ تا ۴ برنامه را روشن بگذارید تا کاربر گیج نشود.',
            '',
            'روی هر برنامه بزنید تا روشن/خاموش شود:',
        ];

        // The buttons are built from the public host; without one there is nothing to point them at,
        // so say so here rather than letting the seller toggle apps that never appear.
        if (PublicUrl::base() === '') {
            $lines[] = '';
            $lines[] = '⚠️ آدرس عمومی ربات تنظیم نشده، بنابراین این دکمه‌ها فعلاً نمایش داده نمی‌شوند.';
        }

        $context->bot->editMessageText(text: implode("\n", $lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function toggleApp(BotContext $context, string $key): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        if (! isset(ClientApps::APPS[$key])) {
            $context->bot->answerCallbackQuery(text: 'برنامه نامعتبر.', show_alert: true);

            return;
        }

        $enabled = ClientApps::enabled($context->tenant);
        $on = ! in_array($key, $enabled, true);

        // Written back explicitly (including as an empty array) so that «all off» persists as a
        // choice instead of reading back as «never configured» and reviving the defaults.
        $next = $on
            ? array_values(array_unique([...$enabled, $key]))
            : array_values(array_diff($enabled, [$key]));

        $context->tenant->update(['branding' => array_merge($context->tenant->branding ?? [], ['install_apps' => $next])]);
        $context->tenant->refresh();

        $context->bot->answerCallbackQuery(text: ClientApps::APPS[$key][0].($on ? ' روشن شد ✅' : ' خاموش شد'));
        $this->apps($context);
    }
}
