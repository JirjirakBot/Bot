<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\TopUpTier;
use App\Services\PricingService;
use App\Support\DeviceMode;
use App\Support\FixedTerms;
use App\Support\Num;
use App\Support\OfferCode;
use App\Support\PaymentKeyboard;
use App\Support\ServiceView;
use App\Support\TopUpPresets;
use App\Support\TopUpPrice;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Buying more of a service you already own — volume, days, devices.
 *
 * Three flows with one shape: a menu of presets, a custom-amount step, and an order that ends at the
 * payment keyboard. They moved together because they share every helper and every refusal, and they
 * could only move at all once PaymentKeyboard left the handler layer — a checkout screen that cannot
 * draw the rails is not a checkout screen.
 *
 * The refusals are the substance here. A top-up on a service the panel will ignore takes real money
 * and changes nothing the customer can see: an uncapped service has no cap to raise, a pool-sold
 * config has no panel to tell, and only the x-ui family enforces a device limit at all. Each is
 * checked in the ORDER BUILDER rather than only in the menu, because the direct callback and the
 * custom-amount wizard can each be entered without passing the menu.
 */
class ServiceTopUpScreen extends BotScreen
{
    /**
     * Shown when a customer asks for a panel-side change on a pool-sold config. Those are handed out
     * from a pre-loaded pool and belong to no panel, so there is nothing to renew, extend or top up.
     */
    public const NO_PANEL = 'این سرویس از انبار محصولات آماده ارائه شده و از داخل ربات قابل تمدید یا افزایش نیست. برای ادامه، با پشتیبانی در تماس باشید.';

    /**
     * Shown when the SERVER this service lives on does not sell the add-on. The seller closed it
     * there — see Panel::sellsExtraGb() — so the answer is renewal, not a different amount.
     */
    public const GB_OFF = 'خرید حجم اضافه برای این سرویس فعال نیست؛ برای ادامهٔ سرویس از «🔄 تمدید» استفاده کنید.';

    /** A fair-use service is sold as unlimited: there is no extra volume to sell, and no cap to name. */
    public const FAIR_USE = 'این سرویس با مصرف منصفانه و بدون سقف حجم فروخته شده و نیازی به خرید حجم اضافه ندارد؛ برای ادامه از «🔄 تمدید» استفاده کنید.';

    public const DAYS_OFF = 'خرید زمان اضافه برای این سرویس فعال نیست؛ برای ادامهٔ سرویس از «🔄 تمدید» استفاده کنید.';

    /** The panel is refusing every change right now — PanelAdminLimits. Temporary, so no «use renewal». */
    public const PANEL_BLOCKED = 'این سرور فعلاً تغییری قبول نمی‌کند؛ کمی بعد دوباره امتحان کنید یا با پشتیبانی در تماس باشید.';

    /**
     * Volume on a service whose TIME is up buys nothing it can use — the panel refuses the connection
     * on the date, not the gigabytes — and the renewal it then needs restores the plan's cap in every
     * reset mode, erasing the volume that was just paid for.
     */
    public const LAPSED = 'زمان این سرویس به پایان رسیده و حجم اضافه روی آن قابل استفاده نیست؛ برای ادامه، سرویس را «🔄 تمدید» کنید.';

    /** A service sold never to end has no date to push: extra days would only give it one. */
    public const NO_EXPIRY = 'زمان این سرویس نامحدود است و نیازی به خرید زمان اضافه ندارد.';

    public const UNLIMITED_GB = 'حجم این سرویس نامحدود است و نیازی به افزایش حجم ندارد.';

    public const USERS_OFF = 'خرید کاربر اضافه برای این سرویس فعال نیست.';

    /** What a customer is told when the amount they typed is outside what the builders accept. */
    public const INVALID_GB = '❌ مقدار نامعتبر است. یک عدد بین ۱ تا ۱۰۰۰۰ ارسال کنید.';

    public const INVALID_DAYS = '❌ مقدار نامعتبر است. یک عدد بین ۱ تا ۳۶۵۰ ارسال کنید.';

    public const INVALID_USERS = '❌ مقدار نامعتبر است. یک عدد بین ۱ تا ۱۰۰ ارسال کنید.';

    /** The quick-pick «+N کاربر» buttons; there is no shop setting for these, unlike volume and days. */
    public const USER_PRESETS = [1, 2, 5, 10];

    public function volume(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }

        if (($refusal = $this->volumeRefusal($account)) !== null) {
            $context->bot->answerCallbackQuery(text: $refusal, show_alert: true);

            return;
        }

        $perGb = $this->volumeUnitPrice($context->tenant, $context->user(), $account);
        $kb = new InlineKeyboardMarkup;
        foreach (array_chunk(TopUpPresets::get($context->tenant, TopUpPresets::GB), 2) as $chunk) {
            $kb->addRow(...array_map(fn (int $g) => new InlineKeyboardButton("{$g} گیگ", callback_data: "svcaddgb:{$account->id}:{$g}"), $chunk));
        }
        $kb->addRow(new InlineKeyboardButton('✏️ مقدار دلخواه', callback_data: "svcaddgbc:{$account->id}"));
        $this->presetsShortcut($context, $kb, 'tpgb');
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "svc:{$account->id}"));

        $text = '➕ افزایش حجم سرویس '.$account->displayName()."\n"
            .ServiceView::statusLine($account)."\n"
            .'💵 قیمت هر گیگ: '.number_format($perGb)." تومان\n"
            .self::bracketLines($context->tenant, $account, TopUpTier::GB, 'گیگ')
            ."\nمقدار حجم اضافه را انتخاب کنید:";
        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * «⚙️ ویرایش این گزینه‌ها» — for the shop's own admin, on the very screen whose buttons they want to
     * change. The setting existed (قیمت‌های پایه ← گزینه‌های افزایش حجم) and was asked for anyway:
     * «مقادیر پیش فرض اینو قابل ویرایش کن». Customers never see it; nor does a reseller's bot, whose
     * buttons are the parent's (TopUpPresets reads the offer source).
     */
    private function presetsShortcut(BotContext $context, InlineKeyboardMarkup $kb, string $callback): void
    {
        if ($context->tenant->type !== 'reseller'
            && $this->guards->admin($context->tenant, (int) $context->bot->userId(), TopUpPresetScreen::SCOPE)->allowed) {
            $kb->addRow(new InlineKeyboardButton('⚙️ ویرایش این گزینه‌ها (فقط ادمین)', callback_data: $callback));
        }
    }

    public function buyVolume(BotContext $context, int $accountId, int $gb): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }
        // Named here as well as in the builder so the alert states the real reason: an already-open
        // top-up screen still carries its preset buttons after the seller closes the add-on, and
        // «این مقدار در دسترس نیست» would tell that customer the wrong thing. An unlimited service is
        // left to the builder (and that generic answer) exactly as before — hence `false`.
        if (($refusal = $this->volumeRefusal($account, checkUnlimited: false)) !== null) {
            $context->bot->answerCallbackQuery(text: $refusal, show_alert: true);

            return;
        }
        $r = $this->volumeOrder($context, $account, $context->user(), $gb);
        if (! $r) {
            $context->bot->answerCallbackQuery(text: 'این مقدار در دسترس نیست؛ یکی از گزینه‌های روی صفحه را انتخاب کنید.', show_alert: true);

            return;
        }
        $context->bot->editMessageText(text: $r['text'], reply_markup: $r['kb']);
        $context->bot->answerCallbackQuery();
    }

    /** Custom-amount entry arrives as a text message (no callback to edit/answer). */
    public function askVolume(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }
        if (($refusal = $this->volumeRefusal($account)) !== null) {
            $context->bot->answerCallbackQuery(text: $refusal, show_alert: true);

            return;
        }
        $user = $context->user();
        $this->wizard->arm($user, "addgbcustom:{$accountId}");
        $context->bot->editMessageText(text: '✏️ مقدار حجم اضافه (گیگابایت) را به عدد ارسال کنید:', reply_markup: $this->stepKeyboard($user));
        $context->bot->answerCallbackQuery();
    }

    /** Custom-amount entry arrives as a text message (no callback to edit/answer). */
    public function saveVolume(BotContext $context, int $accountId, int $gb): void
    {
        $user = $context->user();
        $account = Account::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)->find($accountId);
        if (! $account) {
            $context->bot->sendMessage(text: 'سرویس یافت نشد.', reply_markup: $this->backTo('menu:main', '🏠 منوی اصلی'));

            return;
        }
        // End the flow with the real reason; re-arming the prompt would trap the customer in an
        // "invalid amount" loop that no number can satisfy (an unlimited service included).
        if (($refusal = $this->volumeRefusal($account)) !== null) {
            $context->bot->sendMessage(text: $refusal, reply_markup: $this->backTo("svc:{$account->id}"));

            return;
        }
        $r = $this->volumeOrder($context, $account, $user, $gb);
        if (! $r) {
            $context->bot->sendMessage(text: self::INVALID_GB, reply_markup: $this->cancelRow(false));
            $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => "addgbcustom:{$accountId}"])]);

            return;
        }
        $context->bot->sendMessage(text: $r['text'], reply_markup: $r['kb']);
    }

    // ── Extra time (خرید زمان اضافه) ─────────────────────────────────────

    public function time(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }

        if (($refusal = $this->daysRefusal($account)) !== null) {
            $context->bot->answerCallbackQuery(text: $refusal, show_alert: true);

            return;
        }

        $perDay = TopUpPrice::perDay($context->tenant, $account);
        $kb = new InlineKeyboardMarkup;
        foreach (array_chunk(TopUpPresets::get($context->tenant, TopUpPresets::DAYS), 2) as $chunk) {
            $kb->addRow(...array_map(fn (int $d) => new InlineKeyboardButton("{$d} روز", callback_data: "svcaddtimeset:{$account->id}:{$d}"), $chunk));
        }
        $kb->addRow(new InlineKeyboardButton('✏️ مقدار دلخواه', callback_data: "svcaddtimec:{$account->id}"));
        $this->presetsShortcut($context, $kb, 'tpdays');
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "svc:{$account->id}"));

        $text = '📅 افزایش زمان سرویس '.$account->displayName()."\n"
            .ServiceView::statusLine($account)."\n"
            .'💵 قیمت هر روز: '.number_format($perDay)." تومان\n"
            .self::bracketLines($context->tenant, $account, TopUpTier::DAYS, 'روز')
            ."\nمدت زمان اضافه را انتخاب کنید:";
        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function askDays(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }
        if (($refusal = $this->daysRefusal($account)) !== null) {
            $context->bot->answerCallbackQuery(text: $refusal, show_alert: true);

            return;
        }
        $user = $context->user();
        $this->wizard->arm($user, "addtimecustom:{$accountId}");
        $context->bot->editMessageText(text: '✏️ تعداد روز اضافه را به عدد ارسال کنید:', reply_markup: $this->stepKeyboard($user));
        $context->bot->answerCallbackQuery();
    }

    /** Build an extra-time order and its confirmation screen. Returns [text, keyboard] or null if invalid. */
    public function buyDays(BotContext $context, int $accountId, int $days): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }
        if (($refusal = $this->daysRefusal($account)) !== null) {
            $context->bot->answerCallbackQuery(text: $refusal, show_alert: true);

            return;
        }
        $r = $this->daysOrder($context, $account, $context->user(), $days);
        if (! $r) {
            $context->bot->answerCallbackQuery(text: 'این مقدار در دسترس نیست؛ یکی از گزینه‌های روی صفحه را انتخاب کنید.', show_alert: true);

            return;
        }
        $context->bot->editMessageText(text: $r['text'], reply_markup: $r['kb']);
        $context->bot->answerCallbackQuery();
    }

    /** Custom-amount entry arrives as a text message (no callback to edit/answer). */
    public function saveDays(BotContext $context, int $accountId, int $days): void
    {
        $user = $context->user();
        $account = Account::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)->find($accountId);
        if (! $account) {
            $context->bot->sendMessage(text: 'سرویس یافت نشد.', reply_markup: $this->backTo('menu:main', '🏠 منوی اصلی'));

            return;
        }
        // End the flow with the real reason rather than looping on "invalid amount".
        if (($refusal = $this->daysRefusal($account)) !== null) {
            $context->bot->sendMessage(text: $refusal, reply_markup: $this->backTo("svc:{$account->id}"));

            return;
        }
        $r = $this->daysOrder($context, $account, $user, $days);
        if (! $r) {
            $context->bot->sendMessage(text: self::INVALID_DAYS, reply_markup: $this->cancelRow(false));
            $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => "addtimecustom:{$accountId}"])]);

            return;
        }
        $context->bot->sendMessage(text: $r['text'], reply_markup: $r['kb']);
    }

    // ── Buy extra user / concurrent connection (خرید کاربر اضافه) ─────────

    public function devices(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }
        if (($refusal = $this->usersRefusal($context->tenant, $account)) !== null) {
            $context->bot->answerCallbackQuery(text: $refusal, show_alert: true);

            return;
        }
        $perUser = $this->userUnitPrice($context->tenant);
        $current = (int) $account->ip_limit;
        $kb = new InlineKeyboardMarkup;
        foreach (array_chunk(self::USER_PRESETS, 2) as $chunk) {
            $kb->addRow(...array_map(fn (int $n) => new InlineKeyboardButton("+{$n} کاربر", callback_data: "svcusersset:{$account->id}:{$n}"), $chunk));
        }
        $kb->addRow(new InlineKeyboardButton('✏️ مقدار دلخواه', callback_data: "svcusersc:{$account->id}"));
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "svc:{$account->id}"));

        $hwid = DeviceMode::isHwid($account->panel);
        $text = ($hwid ? '📱 افزایش تعداد دستگاه (HWID) — ' : '👥 افزایش اتصال هم‌زمان (کاربر) — ').$account->displayName()."\n"
            .($hwid ? "تعداد دستگاه فعلی: {$current} دستگاه\n" : "اتصال هم‌زمان فعلی: {$current} کاربر\n")
            .'💵 قیمت هر کاربر: '.number_format($perUser)." تومان\n\nتعداد کاربر اضافه را انتخاب کنید:";
        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function askDevices(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }
        $user = $context->user();
        $this->wizard->arm($user, "addusercustom:{$accountId}");
        $context->bot->editMessageText(text: '✏️ تعداد کاربر اضافه را به عدد ارسال کنید:', reply_markup: $this->stepKeyboard($user));
        $context->bot->answerCallbackQuery();
    }

    /** Build an extra-user order and its confirmation screen. Returns [text, kb] or null if invalid. */
    public function buyDevices(BotContext $context, int $accountId, int $users): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }
        $r = $this->devicesOrder($context, $account, $context->user(), $users);
        if (! $r) {
            $context->bot->answerCallbackQuery(text: 'این مقدار در دسترس نیست؛ یکی از گزینه‌های روی صفحه را انتخاب کنید.', show_alert: true);

            return;
        }
        $context->bot->editMessageText(text: $r['text'], reply_markup: $r['kb']);
        $context->bot->answerCallbackQuery();
    }

    public function saveDevices(BotContext $context, int $accountId, int $users): void
    {
        $user = $context->user();
        $account = Account::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)->find($accountId);
        if (! $account) {
            $context->bot->sendMessage(text: 'سرویس یافت نشد.', reply_markup: $this->backTo('menu:main', '🏠 منوی اصلی'));

            return;
        }
        $r = $this->devicesOrder($context, $account, $user, $users);
        if (! $r) {
            $context->bot->sendMessage(text: self::INVALID_USERS, reply_markup: $this->cancelRow(false));
            $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => "addusercustom:{$accountId}"])]);

            return;
        }
        $context->bot->sendMessage(text: $r['text'], reply_markup: $r['kb']);
    }

    // ── The rules, without Telegram (the mini app reads these too) ───────

    /**
     * Why extra volume cannot be sold on this service, in the bot's own words — or null when it can.
     *
     * One definition for the menu, the preset buttons, the custom-amount wizard, the order builder
     * and the mini app, in the order a customer would meet the reasons. `$checkUnlimited` is false
     * only for the preset tap, which has always left an unlimited service to the builder.
     */
    public function volumeRefusal(Account $account, bool $checkUnlimited = true): ?string
    {
        if ($account->isFairUse()) {
            return self::FAIR_USE;
        }
        // An unlimited service has no cap to raise: the panel correctly ignores the top-up, so the
        // customer would pay for nothing. Say so instead of taking the money.
        if ($checkUnlimited && (float) ($account->data_limit_gb ?? 0) <= 0) {
            return self::UNLIMITED_GB;
        }
        if (! $account->isPanelBacked()) {
            return self::NO_PANEL;
        }
        if (! $account->panel->sellsExtraGb()) {
            return self::GB_OFF;
        }
        if (! $account->panel->acceptsWrites()) {
            return self::PANEL_BLOCKED;
        }
        if (self::lapsed($account)) {
            return self::LAPSED;
        }

        return null;
    }

    /** Why extra days cannot be sold on this service, or null. See volumeRefusal(). */
    public function daysRefusal(Account $account): ?string
    {
        if (! $account->isPanelBacked()) {
            return self::NO_PANEL;
        }
        if (! $account->panel->sellsExtraDays()) {
            return self::DAYS_OFF;
        }
        if (FixedTerms::sellerProfile($account)) {
            return FixedTerms::NO_PARTIAL_TIME;
        }
        if (! $account->panel->acceptsWrites()) {
            return self::PANEL_BLOCKED;
        }
        if (self::timeless($account)) {
            return self::NO_EXPIRY;
        }

        return null;
    }

    /**
     * Why extra users (devices) cannot be sold on this service, or null.
     *
     * Read the capability, not the type string: the service menu (serviceDetail) decides whether to
     * show this button from supportsIpLimit(), so comparing to '3x-ui' by hand here meant the button
     * appeared on the x-ui (علیرضا) fork — which does enforce limitIp — and then refused. A service
     * with no finite device limit (ip_limit 0/null = unlimited on x-ui) has no cap to raise:
     * addUsers() would turn that unlimited service INTO a capped one — the customer paying to be
     * restricted.
     */
    public function usersRefusal(Tenant $tenant, Account $account): ?string
    {
        if (! $account->panel?->supportsIpLimit() || $this->userUnitPrice($tenant) <= 0 || (int) ($account->ip_limit ?? 0) < 1) {
            return self::USERS_OFF;
        }
        if (! $account->panel->acceptsWrites()) {
            return self::PANEL_BLOCKED;
        }

        return null;
    }

    /**
     * Why an add-on invoice drawn earlier must not be charged now, or null: the server was switched
     * off, or stopped taking writes, between the invoice and the payment. Every other order: null.
     */
    public static function invoiceRefusal(Order $order): ?string
    {
        $meta = $order->meta ?? [];
        if (! ($meta['add_gb'] ?? false) && ! ($meta['add_days'] ?? false) && ! ($meta['add_users'] ?? false)) {
            return null;
        }
        $panel = $order->type === 'topup' ? Account::find((int) ($meta['account_id'] ?? 0))?->panel : null;

        return $panel !== null && ! $panel->acceptsWrites() ? self::PANEL_BLOCKED : null;
    }

    /**
     * «🪜 از ۱۰ گیگ به بالا: هر گیگ ۴٬۰۰۰ تومان» lines for the shop's brackets, or nothing. Not shown on a
     * server with its own price: the brackets do not apply there (TopUpPrice::perGbFor).
     */
    private static function bracketLines(Tenant $tenant, Account $account, string $kind, string $unit): string
    {
        $column = $kind === TopUpTier::GB ? 'price_per_gb' : 'price_per_day';
        if ($account->panel?->{$column} !== null) {
            return '';
        }
        $lines = '';
        foreach (TopUpPrice::brackets($tenant, $kind) as $tier) {
            $lines .= '🪜 از '.Num::persian((string) $tier->min_qty)." {$unit} به بالا: هر {$unit} ".number_format($tier->unit_price)." تومان\n";
        }

        return $lines;
    }

    /**
     * The rate this buyer will be charged per extra gigabyte: a reseller on a «💲 سطح قیمت» pays the
     * level's — never more than the shop's own (PricingService::levelGbPrice).
     */
    public function volumeUnitPrice(Tenant $tenant, BotUser $user, Account $account): int
    {
        $retailPerGb = TopUpPrice::perGb($tenant, $account);

        return min($user->activeReseller()?->levelPerGb() ?? $retailPerGb, $retailPerGb);
    }

    /**
     * The brackets of extra volume as this buyer pays them — each bracket's price, held to a reseller
     * level's per-GB price the way volumeUnitPrice() holds the flat one. Empty for a shop with none,
     * and for a server with its own price, where brackets do not apply.
     *
     * @return list<array{min:int, unitPrice:int}>
     */
    public function volumeTiers(Tenant $tenant, BotUser $user, Account $account): array
    {
        if ($account->panel?->price_per_gb !== null) {
            return [];
        }
        $level = $user->activeReseller()?->levelPerGb();

        return array_map(
            fn (TopUpTier $t): array => ['min' => $t->min_qty, 'unitPrice' => min($level ?? $t->unit_price, $t->unit_price)],
            TopUpPrice::brackets($tenant, TopUpTier::GB),
        );
    }

    /**
     * volumeTiers() for extra days.
     *
     * @return list<array{min:int, unitPrice:int}>
     */
    public function daysTiers(Tenant $tenant, Account $account): array
    {
        if ($account->panel?->price_per_day !== null) {
            return [];
        }

        return array_map(
            fn (TopUpTier $t): array => ['min' => $t->min_qty, 'unitPrice' => $t->unit_price],
            TopUpPrice::brackets($tenant, TopUpTier::DAYS),
        );
    }

    public function daysUnitPrice(Tenant $tenant, Account $account): int
    {
        return TopUpPrice::perDay($tenant, $account);
    }

    /** The shop's price per extra user, from the offer source (a sub-bot quotes its owner's). */
    public function userUnitPrice(Tenant $tenant): int
    {
        return (int) (OfferCode::source($tenant)->branding['price_per_user'] ?? 0);
    }

    /** What $gb extra gigabytes cost this buyer on this service. A reseller on a «💲 سطح قیمت» pays the level's. */
    public function volumePrice(Tenant $tenant, Account $account, BotUser $user, int $gb): int
    {
        return app(PricingService::class)->forBuyerGb($user, $gb, TopUpPrice::gbTotal($tenant, $gb, $account));
    }

    public function daysPrice(Tenant $tenant, Account $account, BotUser $user, int $days): int
    {
        return app(PricingService::class)->forBuyer($user, TopUpPrice::daysTotal($tenant, $days, $account));
    }

    public function usersPrice(Tenant $tenant, BotUser $user, int $users): int
    {
        return app(PricingService::class)->forBuyer($user, $users * $this->userUnitPrice($tenant));
    }

    /**
     * The pending extra-volume order for $gb on this service, or null when it cannot be sold.
     *
     * The builder repeats every refusal because svcaddgb arrives as callback_data that can be
     * crafted, and the custom-amount wizard is entered from the awaiting state — a rule checked only
     * where the button is drawn is a rule that takes no money off the table.
     */
    public function mintVolumeOrder(Tenant $tenant, Account $account, BotUser $user, int $gb): ?Order
    {
        if ($gb < 1 || $gb > 10000 || $this->volumeRefusal($account) !== null) {
            return null;
        }

        return $this->mintTopUp($tenant, $user, $account, $this->volumePrice($tenant, $account, $user, $gb), ['add_gb' => $gb]);
    }

    /** The pending extra-time order for $days on this service, or null. See mintVolumeOrder(). */
    public function mintDaysOrder(Tenant $tenant, Account $account, BotUser $user, int $days): ?Order
    {
        if ($days < 1 || $days > 3650 || $this->daysRefusal($account) !== null) {
            return null;
        }

        return $this->mintTopUp($tenant, $user, $account, $this->daysPrice($tenant, $account, $user, $days), ['add_days' => $days]);
    }

    /** The pending extra-users order for $users on this service, or null. See mintVolumeOrder(). */
    public function mintUsersOrder(Tenant $tenant, Account $account, BotUser $user, int $users): ?Order
    {
        if ($users < 1 || $users > 100 || $this->usersRefusal($tenant, $account) !== null) {
            return null;
        }

        return $this->mintTopUp($tenant, $user, $account, $this->usersPrice($tenant, $user, $users), ['add_users' => $users]);
    }

    /**
     * @param  array<string, int>  $what  the one add-on key and its amount — fulfilment reads
     *                                    `add_gb` / `add_days` / `add_users` (and OrderService::addOnSale
     *                                    tells a sale from a free hand-out by them)
     */
    private function mintTopUp(Tenant $tenant, BotUser $user, Account $account, int $price, array $what): Order
    {
        return Order::create([
            'tenant_id' => $tenant->id,
            'bot_user_id' => $user->id,
            'plan_id' => null,
            'type' => 'topup',
            'status' => 'pending',
            'amount' => $price,
            'currency' => $tenant->currency ?? 'IRT',
            'meta' => ['account_id' => $account->id] + $what,
        ]);
    }

    /** Past its end date (a grace window moves the date, so a service in grace is not lapsed). */
    private static function lapsed(Account $account): bool
    {
        return $account->expires_at !== null && $account->expires_at->isPast();
    }

    /** A service with no end date that is not waiting to start: unlimited time. */
    private static function timeless(Account $account): bool
    {
        return ! $account->expires_at && ! $account->starts_on_first_use;
    }

    /** Build an extra-volume order and its confirmation screen. Returns [text, keyboard] or null if invalid. */
    private function volumeOrder(BotContext $context, Account $account, BotUser $user, int $gb): ?array
    {
        if (! $order = $this->mintVolumeOrder($context->tenant, $account, $user, $gb)) {
            return null;
        }

        $text = "➕ افزایش حجم {$gb} گیگ برای سرویس ".$account->displayName()."\n"
            .ServiceView::statusLine($account)."\n"
            .'💰 مبلغ: '.number_format((int) $order->amount)." تومان\n\nروش پرداخت را انتخاب کنید:";

        return ['text' => $text, 'kb' => PaymentKeyboard::forOrder($context->tenant, $order->id, "svc:{$account->id}")];
    }

    /** Build an extra-time order and its confirmation screen. Returns [text, keyboard] or null if invalid. */
    private function daysOrder(BotContext $context, Account $account, BotUser $user, int $days): ?array
    {
        if (! $order = $this->mintDaysOrder($context->tenant, $account, $user, $days)) {
            return null;
        }

        $text = "📅 افزایش {$days} روز برای سرویس ".$account->displayName()."\n"
            .ServiceView::statusLine($account)."\n"
            .'💰 مبلغ: '.number_format((int) $order->amount)." تومان\n\nروش پرداخت را انتخاب کنید:";

        return ['text' => $text, 'kb' => PaymentKeyboard::forOrder($context->tenant, $order->id, "svc:{$account->id}")];
    }

    /** Build an extra-user order and its confirmation screen. Returns [text, kb] or null if invalid. */
    private function devicesOrder(BotContext $context, Account $account, BotUser $user, int $users): ?array
    {
        if (! $order = $this->mintUsersOrder($context->tenant, $account, $user, $users)) {
            return null;
        }

        $newLimit = (int) ($account->ip_limit ?? 0) + $users;
        $text = "👥 افزودن {$users} کاربر به سرویس ".$account->displayName()."\n"
            ."اتصال هم‌زمان جدید: {$newLimit} کاربر\n"
            .'💰 مبلغ: '.number_format((int) $order->amount)." تومان\n\nروش پرداخت را انتخاب کنید:";

        return ['text' => $text, 'kb' => PaymentKeyboard::forOrder($context->tenant, $order->id, "svc:{$account->id}")];
    }
}
