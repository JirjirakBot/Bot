<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Account;
use App\Models\Tenant;
use App\Support\BotSubscription;
use App\Support\ClientApps;
use App\Support\CopyButton;
use App\Support\HelpEntries;
use App\Support\Journey;
use App\Support\PublicUrl;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «🧭 راهنمای اتصال» — from a delivered subscription to a connected app, for the device in the
 * customer's hand.
 *
 * The delivery message already carries one-tap buttons for every app the shop enabled, side by side,
 * labelled with the platforms each one runs on. A customer who does not know which of four names
 * fits their phone is exactly the customer who writes «وصل نمی‌شه» a day later. So this asks one
 * question — which device — remembers the answer (`bot_users.meta.device`, changeable with one tap),
 * and then shows ONE recommended app with three steps, one alternative, and the fallback that always
 * works: copy the link and paste it into the app.
 *
 * ── What it will not do ────────────────────────────────────────────────────────────────────
 *
 * Invent a hand-off. The import buttons are the same https install page the delivery uses
 * (InstallRedirectController), built only for apps the shop enabled; the recommended app prefers the
 * ones whose scheme was verified against the app's own docs (ClientApps::VERIFIED). A device with no
 * enabled one-tap app gets the shop's own download links and the copy-paste steps, never a scheme
 * the app may not have. And it never claims the customer is connected: opening this screen and
 * tapping an import are recorded as exactly that (Journey), not as a working service.
 *
 * The subscription URL is the customer's own credential; it appears only in their chat (the copy
 * button), never in a log or a journey row.
 */
class ConnectGuideScreen extends BotScreen
{
    public const DEVICE_KEY = 'device';

    public const DEVICES = ['android', 'ios', 'windows', 'macos', 'linux'];

    public function show(BotContext $context, int $accountId, ?string $device = null): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }
        $user = $context->user();

        if ($device === 'pick') {
            $device = null;
        } elseif ($device !== null) {
            if (! in_array($device, self::DEVICES, true)) {
                $context->bot->answerCallbackQuery();

                return;
            }
            $user->forceFill(['meta' => array_merge($user->meta ?? [], [self::DEVICE_KEY => $device])])->save();
        } else {
            $remembered = (string) ($user->meta[self::DEVICE_KEY] ?? '');
            $device = in_array($remembered, self::DEVICES, true) ? $remembered : null;
        }

        Journey::mark($context->tenant, $user, Journey::GUIDE, (int) $account->id);

        [$text, $kb] = $device === null
            ? $this->picker($account)
            : self::guide($context->tenant, $account, $device);

        $this->render($context, $text, $kb);
        $context->bot->answerCallbackQuery();
    }

    /** @return array{0:string, 1:InlineKeyboardMarkup} */
    private function picker(Account $account): array
    {
        $kb = InlineKeyboardMarkup::make();
        $buttons = array_map(
            fn (string $d) => InlineKeyboardButton::make(HelpEntries::platformLabel($d), callback_data: "cgdev:{$account->id}:{$d}"),
            self::DEVICES,
        );
        foreach (array_chunk($buttons, 2) as $row) {
            $kb->addRow(...$row);
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "svc:{$account->id}"));

        return ["🧭 راهنمای اتصال\n━━━━━━━━━━━━━━\nروی چه دستگاهی می‌خواهید وصل شوید؟", $kb];
    }

    /**
     * The guide for one device. Static and chat-free so a test can read exactly what a customer sees.
     *
     * @return array{0:string, 1:InlineKeyboardMarkup}
     */
    public static function guide(Tenant $tenant, Account $account, string $device): array
    {
        $deviceName = HelpEntries::PLATFORMS[$device][1] ?? $device;
        $sub = (string) (BotSubscription::deliveredUrl($account) ?? '');
        $hasSub = str_starts_with($sub, 'http');
        $installable = $hasSub && trim((string) $account->sub_token) !== '' && PublicUrl::base() !== '';

        $apps = $installable ? ClientApps::forPlatform($tenant, $device) : [];
        $primary = $apps[0] ?? null;
        $alternative = $apps[1] ?? null;

        $kb = InlineKeyboardMarkup::make();
        $lines = ["📲 اتصال روی {$deviceName}", '━━━━━━━━━━━━━━'];

        if ($primary !== null) {
            $name = ClientApps::APPS[$primary][0];
            $lines[] = "۱. برنامهٔ {$name} را نصب کنید.";
            $lines[] = "۲. «➕ افزودن به {$name}» را بزنید تا اشتراک خودش اضافه شود. اگر برنامه پرسید، «Add» یا «افزودن» را بزنید.";
            $lines[] = '۳. در برنامه یک سرور را انتخاب کنید و دکمهٔ اتصال را بزنید.';

            $row = [InlineKeyboardButton::make("➕ افزودن به {$name}", url: PublicUrl::installLink($primary, (string) $account->sub_token))];
            if ($store = self::downloadLink($tenant, $primary, $device)) {
                $row[] = InlineKeyboardButton::make("⬇️ دانلود {$name}", url: $store);
            }
            $kb->addRow(...$row);
            if ($alternative !== null) {
                $altName = ClientApps::APPS[$alternative][0];
                $kb->addRow(InlineKeyboardButton::make("🔁 برنامهٔ دیگر: {$altName}", url: PublicUrl::installLink($alternative, (string) $account->sub_token)));
            }
        } else {
            // No one-tap app the shop offers runs here: the shop's own download links, then copy-paste.
            $downloads = array_values(array_filter(HelpEntries::customerApps($tenant), fn (array $a) => HelpEntries::platformOf($a) === $device));
            // No download link of the shop's own for this device: name an app the shop works with and
            // link its store page. «یک برنامهٔ V2Ray نصب کنید» named nothing, and a customer who does
            // not know what V2Ray is stopped at step one and opened a ticket.
            if ($downloads === []) {
                foreach (ClientApps::forPlatform($tenant, $device) as $key) {
                    if (($store = self::downloadLink($tenant, $key, $device)) !== null) {
                        $downloads[] = ['name' => ClientApps::APPS[$key][0], 'url' => $store];
                        break;
                    }
                }
            }
            $lines[] = match (true) {
                count($downloads) > 1 => '۱. یکی از برنامه‌های زیر را نصب کنید.',
                $downloads !== [] => '۱. برنامهٔ '.$downloads[0]['name'].' را از دکمهٔ «⬇️» زیر نصب کنید.',
                default => '۱. یک برنامهٔ V2Ray برای '.$deviceName.' نصب کنید (از «📚 راهنما» یا پشتیبانی بپرسید کدام).',
            };
            $lines[] = '۲. لینک اشتراک را با دکمهٔ «📋 کپی لینک اشتراک» کپی کنید.';
            $lines[] = '۳. در برنامه «افزودن اشتراک» یا «Import from clipboard» را بزنید، لینک را بچسبانید و وصل شوید.';
            foreach (array_slice($downloads, 0, 3) as $app) {
                $kb->addRow(InlineKeyboardButton::make('⬇️ '.mb_substr((string) $app['name'], 0, 30), url: (string) $app['url']));
            }
        }

        if ($hasSub) {
            if ($primary !== null) {
                $lines[] = '';
                $lines[] = 'اگر افزودن خودکار کار نکرد: لینک را با «📋 کپی لینک اشتراک» کپی کنید و در برنامه «Import from clipboard» یا «افزودن اشتراک» را بزنید.';
            }
            CopyButton::addTo($kb, CopyButton::for('📋 کپی لینک اشتراک', $sub));
        } else {
            $lines[] = '';
            $lines[] = 'این سرویس لینک اشتراک ندارد؛ کانفیگ‌ها را از «🔗 دریافت لینک و QR» بگیرید و در برنامه اسکن یا وارد کنید.';
            $kb->addRow(InlineKeyboardButton::make('🔗 دریافت لینک و QR', callback_data: "svclink:{$account->id}"));
        }

        $lines[] = '';
        $lines[] = 'هنوز وصل نشدید؟ به پشتیبانی پیام بدهید.';

        $kb->addRow(InlineKeyboardButton::make('🆘 پشتیبانی', callback_data: 'menu:support'));
        $kb->addRow(
            InlineKeyboardButton::make('📱 دستگاه دیگر', callback_data: "cgdev:{$account->id}:pick"),
            InlineKeyboardButton::make('🔙 بازگشت', callback_data: "svc:{$account->id}"),
        );

        return [implode("\n", $lines), $kb];
    }

    /** The shop's own download link for this app on this device first, else the app's known store page. */
    private static function downloadLink(Tenant $tenant, string $key, string $device): ?string
    {
        $name = mb_strtolower(ClientApps::APPS[$key][0]);
        foreach (HelpEntries::customerApps($tenant) as $app) {
            if (HelpEntries::platformOf($app) === $device && str_contains(mb_strtolower((string) ($app['name'] ?? '')), $name)) {
                return (string) $app['url'];
            }
        }

        return ClientApps::storeFor($key, $device);
    }

    /** Edit the guide in place when this tap came from it; otherwise (a photo, an old message) send it. */
    private function render(BotContext $context, string $text, InlineKeyboardMarkup $kb): void
    {
        $message = $context->bot->callbackQuery()?->message;
        if ($message !== null && ($message->text ?? null) !== null) {
            try {
                $context->bot->editMessageText(text: $text, reply_markup: $kb, disable_web_page_preview: true);

                return;
            } catch (Throwable) {
                // Too old to edit, or unchanged: a fresh message is the honest fallback.
            }
        }

        $context->bot->sendMessage(text: $text, reply_markup: $kb, disable_web_page_preview: true);
    }
}
