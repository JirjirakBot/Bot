<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Support\AdminNav;
use App\Support\EmergencyConfig;
use App\Support\Num;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🆘 کانفیگ اضطراری» — the seller's setup of the lifeline handed to an expired customer.
 *
 * A small, short-lived free account so a customer whose service just lapsed can get online long
 * enough to renew: on/off, automatic send after expiry, volume, hours, the cooldown between two
 * requests and the server it is built on. The customer's side is a button on an expired service's
 * card and on the status page; both call {@see request()} / ServiceScreen::emergency(), and the
 * hourly `bot:emergency-configs` sweep does the automatic part.
 *
 * The automatic switchover is off by default: handing out free accounts without being asked is the
 * seller's call. Each number is its own prompt with a cancel button — never several in one message.
 */
class EmergencyScreen extends BotScreen
{
    /** @var array<string,array{0:string,1:float,2:float}> key => [prompt, min, max] */
    private const EMERGENCY_FIELDS = [
        'gb' => ['حجم کانفیگ اضطراری را به گیگ بفرستید (مثلاً 0.5):', 0.1, 50],
        'hours' => ['مدت اعتبار را به ساعت بفرستید (۱ تا ۷۲):', 1, 72],
        'cooldown' => ['فاصله مجاز بین دو درخواست هر کاربر را به روز بفرستید (۰ تا ۹۰):', 0, 90],
    ];

    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $s = EmergencyConfig::forTenant($context->tenant);
        $srvLabel = 'خودکار (اولین پنل سالم)';
        if ($s['panel_id']) {
            $panel = $this->source($context)->panels()->find($s['panel_id']);
            if ($panel) {
                $srvLabel = $panel->name;
            }
        }
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make($s['enabled'] ? '🟢 کانفیگ اضطراری روشن' : '🔴 کانفیگ اضطراری خاموش', callback_data: 'emergency:toggle', style: $s['enabled'] ? Ui::CONFIRM : Ui::DESTRUCTIVE))
            ->addRow(InlineKeyboardButton::make($s['auto_on_expiry'] ? '📤 ارسال خودکار پس از انقضا: روشن' : '📤 ارسال خودکار پس از انقضا: خاموش', callback_data: 'emergency:autotoggle'))
            ->addRow(
                InlineKeyboardButton::make('📊 حجم: '.rtrim(rtrim((string) $s['gb'], '0'), '.').' گیگ', callback_data: 'emgset:gb'),
                InlineKeyboardButton::make('⏳ مدت: '.$s['hours'].' ساعت', callback_data: 'emgset:hours'),
            )
            ->addRow(InlineKeyboardButton::make('🚫 فاصله مجاز: '.$s['cooldown_days'].' روز', callback_data: 'emgset:cooldown'))
            ->addRow(InlineKeyboardButton::make('🖥 پنل: '.$srvLabel, callback_data: 'emgpanel'))
            ->addRow(AdminNav::sectionBack($context->tenant, 'admin:vpn'));
        $context->bot->editMessageText(
            text: "🆘 کانفیگ اضطراری\n━━━━━━━━━━━━━━\n"
                ."به کاربرانی که سرویسشان منقضی شده و راهی برای اتصال ندارند، یک کانفیگ کوچک و کوتاه‌مدت داده می‌شود تا بتوانند وصل شوند و تمدید کنند.\n\n"
                ."با «ارسال خودکار»، بلافاصله پس از انقضا (اگر سرویس فعال دیگری نداشته باشند) برایشان ارسال می‌شود.\n"
                .'کاربر هر «فاصله مجاز» فقط یک‌بار می‌تواند دریافت کند.',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function toggle(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $s = EmergencyConfig::forTenant($context->tenant);
        EmergencyConfig::save($context->tenant, ['enabled' => ! $s['enabled']]);
        AuditLog::record($context->tenant->id, 'emergency.toggled', (int) $context->bot->userId(), $context->tenant, ['enabled' => ! $s['enabled']]);
        $this->index($context);
    }

    public function toggleAuto(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $s = EmergencyConfig::forTenant($context->tenant);
        EmergencyConfig::save($context->tenant, ['auto_on_expiry' => ! $s['auto_on_expiry']]);
        $this->index($context);
    }

    public function askField(BotContext $context, string $key): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        if (! isset(self::EMERGENCY_FIELDS[$key])) {
            $context->bot->answerCallbackQuery(text: 'این دکمه از یک پیام قدیمی است و دیگر کار نمی‌کند. از منو، صفحه را دوباره باز کنید.', show_alert: true);

            return;
        }
        $admin = $context->user();
        $this->wizard->arm($admin, "emergencyset:{$key}");
        $context->bot->editMessageText(text: "🆘 تنظیم کانفیگ اضطراری\n━━━━━━━━━━━━━━\n".self::EMERGENCY_FIELDS[$key][0], reply_markup: $this->stepKeyboard($admin));
        $context->bot->answerCallbackQuery();
    }

    public function saveField(BotContext $context, BotUser $admin, string $key, string $value): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id) || ! isset(self::EMERGENCY_FIELDS[$key])) {
            return;
        }
        [, $min, $max] = self::EMERGENCY_FIELDS[$key];
        $normalized = Num::normalize($value);
        $number = $key === 'gb' ? (float) preg_replace('/[^0-9.]/', '', $normalized) : (int) preg_replace('/\D+/', '', $normalized);
        if ($number < $min || $number > $max) {
            $this->wizard->arm($admin, "emergencyset:{$key}");
            $context->bot->sendMessage(text: 'مقدار خارج از محدوده است. دوباره بفرستید:', reply_markup: $this->stepKeyboard($admin));

            return;
        }
        $field = $key === 'cooldown' ? 'cooldown_days' : $key;
        EmergencyConfig::save($context->tenant, [$field => $key === 'gb' ? round((float) $number, 2) : (int) $number]);
        $context->bot->sendMessage(text: '✅ ذخیره شد.', reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 کانفیگ اضطراری', callback_data: 'admin:emergency')));
    }

    /**
     * Which SERVER a free emergency config is built on.
     *
     * Panels hidden from the shop are on the list, marked. They used to be filtered out on the
     * reasoning that a server taken out of the catalogue should not hand out free accounts — and the
     * shops that keep a cheap panel out of the catalogue do it precisely so the free things come
     * from THERE. Filtered out here, that panel could not even be chosen; and chosen before it was
     * hidden, EmergencyConfig::issue() silently fell back to a paying server. A panel with no
     * sellable location still cannot carry one, so that is what is not offered.
     */
    public function panels(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $panels = $this->source($context)->panels()
            ->whereHas('locations', fn ($q) => $q->where('sale_enabled', true))
            ->orderBy('name')->get();

        $current = EmergencyConfig::forTenant($context->tenant)['panel_id'];
        $kb = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(
            ($current === null ? '✅ ' : '⬜️ ').'♻️ خودکار (اولین پنل سالم)',
            callback_data: 'emgpanelset:0',
        ));
        foreach ($panels as $panel) {
            $dot = $panel->status === 'active' ? '🟢' : '🔴';
            // Said on the button, because pinning one is a deliberate choice and the seller should
            // see which of their servers is the one outside the shop.
            $note = $panel->sellsInShop() ? '' : ' · خارج از فروشگاه';
            $kb->addRow(InlineKeyboardButton::make(
                ($current === $panel->id ? '✅ ' : '⬜️ ')."{$dot} ".Ui::label((string) $panel->name, 24).$note,
                callback_data: "emgpanelset:{$panel->id}",
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 کانفیگ اضطراری', callback_data: 'admin:emergency'));
        $context->bot->editMessageText(
            text: "🖥 پنل کانفیگ اضطراری\n━━━━━━━━━━━━━━\n"
                .($panels->isEmpty()
                    ? 'هیچ پنلی با لوکیشن قابل فروش ندارید. ابتدا یک پنل اضافه کنید و «نمایش در فروشگاه» آن را روشن بگذارید.'
                    : "پنلی که کانفیگ اضطراری روی آن ساخته شود را انتخاب کنید:\n\n"
                        .'اگر آن پنل در دسترس نباشد، برای اینکه کاربر بدون راه نماند از اولین پنل سالم استفاده می‌شود.'),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function setPanel(BotContext $context, int $panelId): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        if ($panelId !== 0 && ! $this->source($context)->panels()->whereKey($panelId)->exists()) {
            $context->bot->answerCallbackQuery(text: 'پنل نامعتبر است.', show_alert: true);

            return;
        }
        EmergencyConfig::save($context->tenant, ['panel_id' => $panelId ?: null]);
        $context->bot->answerCallbackQuery(text: 'پنل ذخیره شد ✅');
        $this->index($context);
    }

    /** Customer requests an emergency config from the status page (user-level, cooldown-guarded). */
    public function request(BotContext $context): void
    {
        $user = $context->user();
        $status = EmergencyConfig::issue($context->tenant, $user);
        $message = EmergencyConfig::message($status);
        $context->bot->answerCallbackQuery(text: $message, show_alert: true);
    }
}
