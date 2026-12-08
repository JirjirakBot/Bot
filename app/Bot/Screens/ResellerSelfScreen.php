<?php

namespace App\Bot\Screens;

use App\Bot\BotFactory;
use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Support\BotMenuButton;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\PaymentKeyboard;
use App\Support\ResellerBotState;
use App\Support\ResellerInfo;
use App\Support\Ui;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Telegram\Types\Command\BotCommand;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * A reseller's own bot, from the reseller's side.
 *
 * They are an admin of this bot and not the owner of the shop: their customers and wallet are theirs,
 * the catalogue and the panels are the parent's. This screen is everything that IS theirs — applying
 * to become one, seeing their credit and limits, naming their brand, and giving the bot its token.
 *
 * ── The setup checklist exists because a half-configured sub-bot sells nothing ──────────────
 *
 * A reseller who has a token but no brand, or a brand but no channels, has a bot that technically
 * runs and disappoints every customer who opens it. `setup` is the list of what is still missing, and
 * it can be dismissed — a reseller who has decided not to set a logo should not be nagged forever.
 */
class ResellerSelfScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        $user = $context->user();
        $reseller = $user->reseller;

        // Not a reseller, or not yet: the application side (ResellerApplyScreen) — the intro and its
        // form, or where a filed application stands and the conversation about it.
        if (! $reseller) {
            app(ResellerApplyScreen::class)->intro($context);

            return;
        }
        if ($reseller->status === 'pending') {
            app(ResellerApplyScreen::class)->status($context, $reseller);

            return;
        }

        if ($reseller->status === 'active') {
            $bots = $reseller->liveBots()->orderBy('id')->get();
            $expLine = $reseller->isAdvanced() && $reseller->expires_at ? "\n⏳ انقضای نمایندگی: ".Jalali::date($reseller->expires_at) : '';
            $ceilLine = $reseller->isAdvanced() && $reseller->credit_ceiling > 0 ? "\n🧾 سقف بدهی: ".number_format($reseller->credit_ceiling).' تومان' : '';
            $text = "🤝 مدیریت نمایندگی\n━━━━━━━━━━━━━━\n"
                .'💳 اعتبار: '.number_format($reseller->credit)." تومان\n"
                ."🎖 سطح: {$reseller->tierLabel()}\n"
                // Only while it prices them: a lapsed N2 buys at retail (PricingService::quoteAmount),
                // and a level shown beside that was a price they would not be given.
                .($reseller->isTrading() && $reseller->priceLevel ? '💲 سطح قیمت: '.$reseller->priceLevel->name.' — هر گیگ '.number_format($reseller->priceLevel->price_per_gb)." تومان\n" : '')
                .'٪ تخفیف شما: '.$reseller->discountLabel().$ceilLine.$expLine."\n"
                .'🤖 ربات‌های اختصاصی: '.$bots->count().' از '.$reseller->maxBots();
            $kb = InlineKeyboardMarkup::make();
            // The reseller's own shelf — «🤝 فقط نماینده» plans and, on a price level, a custom build —
            // priced for them (PricingService). The ordinary buy flow, entered from here so a reseller
            // does not have to know that the customer menu's «خرید» is also theirs.
            if ($reseller->isTrading()) {
                $kb->addRow(InlineKeyboardButton::make('🛒 خرید سرویس با قیمت نمایندگی', callback_data: 'menu:buy', style: Ui::CONFIRM));
            }
            $kb
                // Paid to the shop like any purchase, credited on approval (OrderService).
                ->addRow(InlineKeyboardButton::make('💳 شارژ اعتبار', callback_data: 'rcredit', style: Ui::PRIMARY))
                ->addRow(InlineKeyboardButton::make($bots->isEmpty() ? '🤖 ساخت ربات اختصاصی' : '🤖 ربات‌های من ('.$bots->count().')', callback_data: 'resbots'));
            $kb->addRow(InlineKeyboardButton::make('🎖 سطح و محدودیت‌ها', callback_data: 'reseller:limits'));
            $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'menu:main'));
        } else {
            $text = 'نمایندگی شما غیرفعال است.';
            $kb = $this->backTo('menu:main', '🏠 منوی اصلی');
        }

        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** Quick amounts on «💳 شارژ اعتبار». */
    public const CREDIT_STEPS = [200_000, 500_000, 1_000_000, 2_000_000, 5_000_000];

    public const CREDIT_MIN = 50_000;

    /**
     * «💳 شارژ اعتبار» — a reseller raising their own credit line by paying the shop, through the
     * shop's own payment rails. It was «برای شارژ اعتبار با فروشنده اصلی هماهنگ کنید» and a message to
     * the owner, who then typed the amount in by hand.
     */
    public function creditMenu(BotContext $context): void
    {
        $reseller = $this->creditReseller($context);
        if (! $reseller) {
            return;
        }
        $kb = InlineKeyboardMarkup::make();
        foreach (array_chunk(self::CREDIT_STEPS, 2) as $pair) {
            $kb->addRow(...array_map(fn (int $a) => InlineKeyboardButton::make(number_format($a).' ت', callback_data: "rcreditamt:{$a}"), $pair));
        }
        $kb->addRow(InlineKeyboardButton::make('✍️ مبلغ دلخواه', callback_data: 'rcreditask'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'reseller:menu'));
        $context->bot->editMessageText(text: Ui::screen(
            '💳 شارژ اعتبار نمایندگی',
            Ui::field('💰', 'اعتبار فعلی', number_format((int) $reseller->credit).' تومان'),
            '',
            'مبلغ را انتخاب کنید. پس از تأیید پرداخت، همین مبلغ به اعتبار شما اضافه می‌شود.',
        ), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function askCreditAmount(BotContext $context): void
    {
        if (! $this->creditReseller($context)) {
            return;
        }
        $this->ask($context, $context->user(), 'rcreditamt', Ui::screen('✍️ مبلغ دلخواه', 'مبلغ شارژ را به تومان بفرستید (حداقل '.Num::persian(number_format(self::CREDIT_MIN)).'):'), edit: true);
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter: 'rcreditamt' (ANSWER). */
    public function saveCreditAmount(BotContext $context, BotUser $user, string $text): void
    {
        $amount = Num::whole($text);
        if (self::creditAmountRefused($amount)) {
            $this->reask($context, $user, 'rcreditamt', self::creditAmountPrompt());

            return;
        }
        $user->update(['meta' => $this->wizard->withoutTransient($user->meta ?? [])]);
        $this->creditInvoice($context, $amount, edit: false);
    }

    public function creditAmount(BotContext $context, int $amount): void
    {
        if (! in_array($amount, self::CREDIT_STEPS, true)) {
            $context->bot->answerCallbackQuery(text: 'این مبلغ معتبر نیست.', show_alert: true);

            return;
        }
        $this->creditInvoice($context, $amount, edit: true);
    }

    private function creditInvoice(BotContext $context, int $amount, bool $edit): void
    {
        $reseller = $this->creditReseller($context, quiet: ! $edit);
        if (! $reseller) {
            return;
        }
        $user = $context->user();
        // One pending invoice per amount, as the wallet top-up does — a reseller comparing rails
        // must not leave a trail of identical orders behind.
        $order = Order::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)
            ->where('type', 'topup')->where('status', 'pending')->where('amount', $amount)
            ->where('meta->reseller_credit', $reseller->id)
            // Never one whose receipt (or TXID) is with a reviewer — the wallet top-up's rule, for
            // the same reason: a second transfer filed on it finds nothing left to pay.
            ->whereDoesntHave('payments', fn ($q) => $q->awaitingReview())
            ->where('created_at', '>=', now()->subHours(6))->latest('id')->first()
            ?? Order::create([
                'tenant_id' => $context->tenant->id,
                'bot_user_id' => $user->id,
                'plan_id' => null,
                'type' => 'topup',
                'status' => 'pending',
                'amount' => $amount,
                'currency' => $context->tenant->currency ?? 'IRT',
                // A wallet load in every respect but where the money lands — see OrderService.
                'meta' => ['wallet_topup' => true, 'reseller_credit' => $reseller->id],
            ]);

        $text = Ui::screen('💳 شارژ اعتبار · '.number_format($amount).' تومان', 'روش پرداخت را انتخاب کنید:');
        $kb = PaymentKeyboard::forOrder($context->tenant, $order->id, 'rcredit');
        $edit
            ? $context->bot->editMessageText(text: $text, reply_markup: $kb)
            : $context->bot->sendMessage(text: $text, reply_markup: $kb);
        if ($edit) {
            $context->bot->answerCallbackQuery();
        }
    }

    /** The most a single reseller-credit top-up may be, in Toman. */
    public const CREDIT_MAX = 1_000_000_000;

    /** Is this typed amount outside what a reseller may top their credit up by? */
    public static function creditAmountRefused(?int $amount): bool
    {
        return $amount === null || $amount < self::CREDIT_MIN || $amount > self::CREDIT_MAX;
    }

    /** The sentence that names the accepted range, as the bot asks it again. */
    public static function creditAmountPrompt(): string
    {
        return 'یک عدد بین '.Num::persian(number_format(self::CREDIT_MIN)).' و '.Num::persian(number_format(self::CREDIT_MAX)).' تومان بفرستید:';
    }

    /**
     * The reseller whose credit this customer may top up here: an ACTIVE one, asking from the shop
     * they applied to — a reseller's own sub-bot has no «شارژ اعتبار».
     */
    public static function creditResellerOf(Tenant $tenant, BotUser $user): ?Reseller
    {
        $reseller = $tenant->type !== 'reseller' ? $user->reseller : null;

        return $reseller?->status === 'active' ? $reseller : null;
    }

    private function creditReseller(BotContext $context, bool $quiet = false): ?Reseller
    {
        $reseller = self::creditResellerOf($context->tenant, $context->user());
        if ($reseller !== null) {
            return $reseller;
        }
        $quiet
            ? $context->bot->sendMessage(text: 'نمایندگی فعالی برای شما پیدا نشد.')
            : $context->bot->answerCallbackQuery(text: 'نمایندگی فعالی برای شما پیدا نشد.', show_alert: true);

        return null;
    }

    /** «📝 ثبت درخواست نمایندگی» — now the shop's form first (ResellerApplyScreen). */
    public function apply(BotContext $context): void
    {
        app(ResellerApplyScreen::class)->start($context);
    }

    // ── Free-text input router (token entry, etc.) ───────────────────────

    /**
     * «🎖 سطح و محدودیت‌ها» for a reseller — reachable from their own sub-bot admin and from the
     * reseller panel in the parent bot, rendering the same text either way.
     */
    public function limits(BotContext $context): void
    {
        // Their own sub-bot resolves the reseller from the tenant; the parent bot from the tapper.
        $reseller = $this->ownerOf($context) ?? $context->user()->reseller;
        if (! $reseller) {
            $context->bot->answerCallbackQuery(text: 'نمایندگی برای شما ثبت نشده است.', show_alert: true);

            return;
        }

        $back = $context->tenant->type === 'reseller' ? 'admin:menu' : 'reseller:menu';
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🎖 سطح من', callback_data: 'reseller:mylevel'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: $back));

        $context->bot->editMessageText(text: ResellerInfo::resellerText($reseller), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** The reseller who owns this bot, if it's a reseller sub-bot (their record is keyed by sub-tenant). */
    public function ownerOf(BotContext $context): ?Reseller
    {
        return $context->tenant->type === 'reseller' ? Reseller::owning($context->tenant) : null;
    }

    // ── Brand name ──────────────────────────────────────────────────────

    /**
     * «✏️ نام برند فروشگاه» from the menu of a bot, or the old button in the parent bot.
     *
     * Inside one of the reseller's bots it renames THAT bot — a reseller with two shops names each —
     * and only for that bot's admins. In the parent bot it is the primary bot; each bot also has its
     * own «✏️ نام برند» on its card in «🤖 ربات‌های من».
     */
    public function askBrand(BotContext $context): void
    {
        $user = $context->user();
        if (! $this->brandTarget($context, $user)) {
            $context->bot->answerCallbackQuery(text: 'ابتدا ربات اختصاصی بسازید.', show_alert: true);

            return;
        }
        $this->wizard->arm($user, 'resbrand');
        $context->bot->editMessageText(text: "✏️ نام برند فروشگاه\nنامی که در ربات اختصاصی شما به مشتریان نمایش داده می‌شود را بفرستید:", reply_markup: $this->stepKeyboard($user));
        $context->bot->answerCallbackQuery();
    }

    public function saveBrand(BotContext $context, BotUser $user, string $name): void
    {
        $bot = $this->brandTarget($context, $user);
        if (! $bot) {
            $context->bot->sendMessage(
                text: 'برای تغییر نام برند، اول باید نمایندهٔ فعال باشید و ربات اختصاصی خودتان را ساخته باشید.',
                reply_markup: $this->backTo('reseller:menu'),
            );

            return;
        }

        $this->applyBrand($context, $user, $bot, $name, 'resbrand', $this->backTo('menu:main', '🏠 منوی اصلی'));
    }

    /** «✏️ نام برند» on one bot's card. */
    public function askBotBrand(BotContext $context, int $botId): void
    {
        [$reseller, $bot] = $this->myBotOrAlert($context, $botId);
        if (! $bot) {
            return;
        }
        $user = $context->user();
        $this->wizard->arm($user, "resbotbrand:{$bot->id}");
        $context->bot->editMessageText(
            text: '✏️ نام برند برای '.ResellerBotState::row($bot, $reseller)."\nنامی که در این ربات به مشتریان نمایش داده می‌شود را بفرستید:",
            reply_markup: $this->stepKeyboard($user),
        );
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter: 'resbotbrand' (KEYED_INT) — the bot id rides the step. */
    public function saveBotBrand(BotContext $context, BotUser $user, int $botId, string $name): void
    {
        $reseller = $this->activeReseller($user);
        $bot = $reseller?->liveBots()->whereKey($botId)->first();
        if (! $bot) {
            $context->bot->sendMessage(text: 'این ربات پیدا نشد؛ ممکن است حذف شده باشد.', reply_markup: $this->backTo('resbots'));

            return;
        }

        $this->applyBrand($context, $user, $bot, $name, "resbotbrand:{$bot->id}", $this->backTo("resbot:{$bot->id}", '🔙 بازگشت'));
    }

    private function applyBrand(BotContext $context, BotUser $user, Tenant $bot, string $name, string $step, InlineKeyboardMarkup $back): void
    {
        $name = trim($name);
        if ($name === '') {
            $this->wizard->arm($user, $step);
            $context->bot->sendMessage(text: 'نام خالی است. دوباره بفرستید:', reply_markup: $this->stepKeyboard($user));

            return;
        }
        $name = Ui::label($name);
        $bot->update([
            'name' => $name,
            'branding' => array_merge($bot->branding ?? [], ['name' => $name]),
        ]);
        $context->bot->sendMessage(text: "✅ نام برند فروشگاه شما به «{$name}» تغییر کرد.", reply_markup: $back);
    }

    /** Which bot a «نام برند» from this context renames, or null when this person may not. */
    private function brandTarget(BotContext $context, BotUser $user): ?Tenant
    {
        if ($context->tenant->type === 'reseller') {
            $owner = $this->ownerOf($context);

            return $owner?->status === 'active' && $this->guards->isAdmin($context->tenant, (int) $user->telegram_id)
                ? $context->tenant
                : null;
        }

        $reseller = $this->activeReseller($user);
        if (! $reseller) {
            return null;
        }
        $primary = $reseller->ownTenant;

        return $primary && ! $primary->isRemoved() ? $primary : $reseller->liveBots()->orderBy('id')->first();
    }

    // ── «🤖 ربات‌های من» ─────────────────────────────────────────────────

    /** The reseller's bots: one row each with its state, 🗑 per row, and ➕ to add another. */
    public function bots(BotContext $context): void
    {
        $reseller = $this->activeReseller($context->user());
        if (! $reseller) {
            $context->bot->answerCallbackQuery(text: 'فقط نمایندگان فعال.', show_alert: true);

            return;
        }

        $bots = $reseller->liveBots()->orderBy('id')->get();
        $lines = [
            '🤖 ربات‌های من',
            '━━━━━━━━━━━━━━',
            '📦 '.$bots->count().' از '.$reseller->maxBots().' ربات',
            '',
            $bots->isEmpty()
                ? 'هنوز رباتی نساخته‌اید. با «➕ افزودن ربات» توکن رباتی را که از @BotFather گرفته‌اید بفرستید.'
                : '✅ فعال · ⏸ متوقف‌شده توسط شما · ⛔ غیرفعال‌شده توسط مدیر',
        ];

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('➕ افزودن ربات', callback_data: 'resbotnew'));
        foreach ($bots as $bot) {
            $kb->addRow(
                InlineKeyboardButton::make(ResellerBotState::row($bot, $reseller), callback_data: "resbot:{$bot->id}"),
                InlineKeyboardButton::make('🗑', callback_data: "resbotdelask:{$bot->id}"),
            );
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'reseller:menu'));

        $context->bot->editMessageText(text: implode("\n", $lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** One bot's card: its state, its numbers, and what the reseller may do with it. */
    public function bot(BotContext $context, int $botId): void
    {
        [$reseller, $bot] = $this->myBotOrAlert($context, $botId);
        if (! $bot) {
            return;
        }

        $state = $bot->resellerBotState($reseller);
        // Read from the parent bot about a sub-tenant, so past the automatic tenant scope.
        $customers = BotUser::acrossTenants()->where('tenant_id', $bot->id)->count();
        $sales = Order::acrossTenants()->where('tenant_id', $bot->id)->sales()->count();

        $text = '🤖 '.($bot->bot_username ? '@'.$bot->bot_username : '#'.$bot->id)."\n━━━━━━━━━━━━━━\n"
            .'🏷 نام فروشگاه: '.$bot->brandName()."\n"
            .'وضعیت: '.ResellerBotState::icon($state).' '.ResellerBotState::label($state)."\n"
            .'👥 مشتریان: '.number_format($customers).' · 🛒 فروش موفق: '.number_format($sales)
            .($state === 'disabled' ? "\n\n⛔ این ربات را مدیر فروشگاه غیرفعال کرده است؛ فقط مدیر می‌تواند آن را دوباره فعال کند." : '');

        $kb = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make('🔑 تعویض توکن', callback_data: "resbottok:{$bot->id}"),
            InlineKeyboardButton::make('✏️ نام برند', callback_data: "resbotbrand:{$bot->id}"),
        );
        if (! $bot->isAdminDisabled()) {
            $kb->addRow(InlineKeyboardButton::make(
                $bot->isResellerPaused() ? '▶️ ادامهٔ فعالیت ربات' : '⏸ توقف موقت ربات',
                callback_data: "resbotpause:{$bot->id}",
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('🗑 حذف ربات', callback_data: "resbotdelask:{$bot->id}"));
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'resbots'));

        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * ⏸ / ▶️ — the reseller's own pause. It never lifts an admin's disable: that switch is not theirs,
     * and the status is derived from both, so resuming here leaves an admin-disabled bot off.
     */
    public function togglePause(BotContext $context, int $botId): void
    {
        [$reseller, $bot] = $this->myBotOrAlert($context, $botId);
        if (! $bot) {
            return;
        }
        if ($bot->isAdminDisabled()) {
            $context->bot->answerCallbackQuery(text: 'این ربات توسط مدیر فروشگاه غیرفعال شده و فقط مدیر می‌تواند آن را فعال کند.', show_alert: true);

            return;
        }

        $pausing = ! $bot->isResellerPaused();
        $bot->forceFill(['reseller_paused_at' => $pausing ? now() : null])->save();
        $bot->syncResellerBotStatus($reseller);
        AuditLog::record($context->tenant->id, $pausing ? 'reseller.bot_paused' : 'reseller.bot_resumed', (int) $context->bot->userId(), $bot);

        $context->bot->answerCallbackQuery(text: $pausing ? 'ربات متوقف شد ⏸' : 'ربات دوباره فعال شد ▶️');
        $this->bot($context, $bot->id);
    }

    public function confirmDelete(BotContext $context, int $botId): void
    {
        [$reseller, $bot] = $this->myBotOrAlert($context, $botId);
        if (! $bot) {
            return;
        }
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "resbotdelok:{$bot->id}"))
            ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "resbot:{$bot->id}"));
        $context->bot->editMessageText(
            text: '⚠️ حذف ربات '.ResellerBotState::row($bot, $reseller)."\n\n"
                ."ربات از کار می‌افتد و دیگر به مشتریان جواب نمی‌دهد.\n"
                .'مشتریان، سرویس‌ها و سفارش‌های آن پاک نمی‌شوند؛ اگر بعداً همین ربات را دوباره اضافه کنید، همه برمی‌گردند. مطمئنید؟',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * 🗑 — a status, never a row delete: the customers, their services and the orders the credit
     * ledger points at all hang off this tenant. The webhook goes, so Telegram stops delivering.
     */
    public function delete(BotContext $context, int $botId): void
    {
        [$reseller, $bot] = $this->myBotOrAlert($context, $botId);
        if (! $bot) {
            return;
        }

        $bot->forceFill(['removed_at' => now()])->save();
        $bot->syncResellerBotStatus($reseller);
        $reseller->repointPrimary();
        AuditLog::record($context->tenant->id, 'reseller.bot_removed', (int) $context->bot->userId(), $bot);

        try {
            if ($bot->bot_token) {
                BotFactory::make($bot->bot_token)->deleteWebhook();
            }
        } catch (Throwable $e) {
            report($e);
        }

        $context->bot->answerCallbackQuery(text: '🗑 ربات حذف شد.');
        $this->bots($context);
    }

    /** ➕ — the limit is checked here AND on the token, since the message can outlive the answer. */
    public function askNewBot(BotContext $context): void
    {
        $user = $context->user();
        $reseller = $this->activeReseller($user);
        if (! $reseller) {
            $context->bot->answerCallbackQuery(text: 'فقط نمایندگان فعال.', show_alert: true);

            return;
        }
        if (! $reseller->canAddBot()) {
            $context->bot->answerCallbackQuery(text: $this->limitText($reseller), show_alert: true);

            return;
        }

        $this->wizard->arm($user, 'resbotadd');
        $context->bot->editMessageText(
            text: "➕ افزودن ربات\n━━━━━━━━━━━━━━\nیک ربات تازه در @BotFather بسازید و توکن آن را همینجا بفرستید:",
            reply_markup: $this->stepKeyboard($user),
        );
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter: 'resbotadd' (ANSWER). */
    public function saveNewBot(BotContext $context, BotUser $user, string $token): void
    {
        $reseller = $this->activeReseller($user);
        if (! $reseller) {
            $context->bot->sendMessage(text: 'شما نماینده فعال نیستید.', reply_markup: $this->backTo('menu:main'));

            return;
        }

        $this->attachToken($context, $user, $reseller, null, $token, 'resbotadd');
    }

    /** 🔑 — replace the token of THIS bot; its shop, customers and settings stay. */
    public function askReplaceToken(BotContext $context, int $botId): void
    {
        [, $bot] = $this->myBotOrAlert($context, $botId);
        if (! $bot) {
            return;
        }
        $user = $context->user();
        $this->wizard->arm($user, "resbottoken:{$bot->id}");
        $context->bot->editMessageText(
            text: "🔑 تعویض توکن @{$bot->bot_username}\n━━━━━━━━━━━━━━\nتوکن جدید را از @BotFather بفرستید. تنظیمات، مشتریان و سفارش‌های این ربات حفظ می‌شوند:",
            reply_markup: $this->stepKeyboard($user),
        );
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter: 'resbottoken' (KEYED_INT). */
    public function saveReplacedToken(BotContext $context, BotUser $user, int $botId, string $token): void
    {
        $reseller = $this->activeReseller($user);
        $bot = $reseller?->liveBots()->whereKey($botId)->first();
        if (! $reseller || ! $bot) {
            $context->bot->sendMessage(text: 'این ربات پیدا نشد؛ ممکن است حذف شده باشد.', reply_markup: $this->backTo('resbots'));

            return;
        }

        $this->attachToken($context, $user, $reseller, $bot, $token, "resbottoken:{$bot->id}");
    }

    /**
     * The old single-bot step (`reseller_token`), still armed in chats from before the bot list:
     * creates the first bot, or swaps the token of the primary one — exactly what it always did.
     */
    public function saveToken(BotContext $context, BotUser $user, string $token): void
    {
        $reseller = $this->activeReseller($user);

        if (! $reseller) {
            $context->bot->sendMessage(text: 'شما نماینده فعال نیستید.', reply_markup: $this->backTo('menu:main'));

            return;
        }

        $primary = $reseller->ownTenant;
        $target = $primary && ! $primary->isRemoved() ? $primary : $reseller->liveBots()->orderBy('id')->first();

        $this->attachToken($context, $user, $reseller, $target, $token, 'reseller_token');
    }

    /**
     * Put a token on a bot: a brand-new one, a deleted one coming back, or an existing one whose
     * token is being replaced.
     *
     * Replacing swaps the TOKEN of an existing shop — it is not a re-registration. Re-seeding
     * branding/switches/name there wiped everything the reseller had configured (brand name, admin
     * ids, FAQs, apps, notification channels, menu layout, every toggle they had turned off) the
     * moment they moved to a new bot. Defaults are for a NEW shop only.
     */
    private function attachToken(BotContext $context, BotUser $user, Reseller $reseller, ?Tenant $target, string $token, string $retryStep): void
    {
        $token = trim($token);

        try {
            $child = BotFactory::make($token);
            $me = $child->getMe();
        } catch (Throwable $e) {
            report($e);
            $this->wizard->arm($user, $retryStep);
            $context->bot->sendMessage(text: '❌ توکن نامعتبر است یا ربات در دسترس نیست. توکن را بررسی و دوباره ارسال کنید:', reply_markup: $this->stepKeyboard($user));

            return;
        }

        $username = (string) ($me->username ?? '');
        // A live bot of theirs by that name first, then the latest deleted one. Newest-first alone
        // could pick a deleted row over a live one of the same name (a token moved onto another of
        // their bots) and revive it: two live shops on one token, the webhook on only one.
        $mine = $username === '' ? null
            : ($reseller->liveBots()->where('bot_username', $username)->orderByDesc('id')->first()
                ?? $reseller->bots()->where('bot_username', $username)->orderByDesc('id')->first());

        if ($target === null) {
            if ($mine && ! $mine->isRemoved()) {
                $context->bot->sendMessage(text: "این ربات (@{$username}) از قبل در لیست ربات‌های شماست.", reply_markup: $this->backTo("resbot:{$mine->id}", '🤖 مشاهدهٔ ربات'));

                return;
            }
            if (! $reseller->canAddBot()) {
                $context->bot->sendMessage(text: $this->limitText($reseller), reply_markup: $this->backTo('resbots', '🔙 بازگشت'));

                return;
            }
            // The same bot deleted earlier comes back as the same shop, with its customers.
            $target = $mine;
        } elseif ($mine && $mine->id !== $target->id && ! $mine->isRemoved()) {
            $context->bot->sendMessage(text: "@{$username} یکی دیگر از ربات‌های شماست. برای این ربات توکن ربات دیگری بفرستید.", reply_markup: $this->backTo("resbot:{$target->id}", '🤖 مشاهدهٔ ربات'));

            return;
        }

        // A bot another shop is running. Pointing its webhook here would silently take it over.
        // Another reseller's bot counts while it is theirs at all — paused, suspended or switched
        // off by its shop's admin is still theirs, and taking it over is how an admin's disable
        // would be laundered through a second reseller account.
        $takenElsewhere = $username !== '' && Tenant::where('bot_username', $username)
            ->whereNull('removed_at')
            ->where(fn ($q) => $q->where('status', 'active')->orWhereNotNull('reseller_id'))
            ->where(fn ($q) => $q->whereNull('reseller_id')->orWhere('reseller_id', '!=', $reseller->id))
            ->when($target, fn ($q) => $q->whereKeyNot($target->id))
            ->exists();
        // The shop's OWN bot, by token. The username check above misses it while the shop row has no
        // username yet (the webhook was never armed, or Telegram did not answer at create time), and
        // pointing the webhook of the shop's own bot at a reseller's tenant would hand its customers
        // to the reseller.
        $root = Tenant::root();
        if (! $takenElsewhere && $root !== null && $root->bot_token !== null && $root->id !== $target?->id
            && hash_equals((string) $root->bot_token, $token)) {
            $takenElsewhere = true;
        }
        if ($takenElsewhere) {
            $this->wizard->arm($user, $retryStep);
            $context->bot->sendMessage(text: "❌ ربات @{$username} به فروشگاه دیگری متصل است. توکن ربات دیگری بفرستید:", reply_markup: $this->stepKeyboard($user));

            return;
        }

        $isNew = $target === null;
        $revived = $target?->isRemoved() ?? false;
        $oldToken = $target?->bot_token;

        $defaults = $isNew ? [
            'name' => ($user->first_name ?? 'Reseller').' Store',
            'slug' => 'r'.$reseller->id.'-'.Str::lower(Str::random(6)),
            'webhook_secret' => Str::random(40),
            'currency' => $context->tenant->currency,
            'locale' => $context->tenant->locale,
            'branding' => ['name' => ($user->first_name ?? 'Reseller').' Store', 'admin_ids' => [$user->telegram_id]],
            'switches' => ['bot' => true, 'sales' => true],
            'status' => 'active',
        ] : [];

        $target ??= new Tenant;
        $target->fill(array_merge($defaults, [
            'type' => 'reseller',
            'parent_tenant_id' => $context->tenant->id,
            'reseller_id' => $reseller->id,
            'bot_token' => $token,
            'bot_username' => $me->username,
            'removed_at' => null,
        ]));
        $target->save();

        // Running or not is derived: a revived or re-tokened bot the admin disabled stays disabled.
        $target->syncResellerBotStatus($reseller);
        $reseller->repointPrimary();
        AuditLog::record($context->tenant->id, $isNew ? 'reseller.bot_added' : ($revived ? 'reseller.bot_revived' : 'reseller.bot_token_replaced'), (int) $user->telegram_id, $target);

        try {
            $base = rtrim((string) config('services.telegram.webhook_base_url'), '/');
            $child->setWebhook($base.'/bot/webhook/'.$target->webhook_secret, secret_token: $target->webhook_secret);
            $child->setMyCommands([
                BotCommand::make(command: 'start', description: 'شروع'),
            ]);
            // The reseller's own bot gets the reseller's own mini-app on its menu button — otherwise
            // it inherits whatever URL was typed into BotFather, which is how a customer of one shop
            // ends up looking at another's storefront. See BotMenuButton.
            BotMenuButton::apply($child, $target);
        } catch (Throwable $e) {
            report($e);
        }

        // Stop the bot they just replaced from still receiving updates for this shop (its webhook
        // points at the same secret, so it would keep answering customers with the new bot's voice).
        if ($oldToken && $oldToken !== $token) {
            try {
                BotFactory::make($oldToken)->deleteWebhook();
            } catch (Throwable $e) {
                report($e);
            }
        }

        $state = $target->resellerBotState($reseller);
        $text = match (true) {
            $revived => "♻️ ربات @{$me->username} دوباره به لیست شما برگشت.\nمشتریان و سفارش‌های قبلی آن سر جایشان هستند.",
            $isNew => "✅ ربات اختصاصی شما با موفقیت فعال شد.\n━━━━━━━━━━━━━━\n🤖 @{$me->username}\n\nاکنون مشتریان شما می‌توانند از این ربات خرید کنند.",
            default => "✅ توکن ربات عوض شد.\n━━━━━━━━━━━━━━\n🤖 @{$me->username}\n\nتنظیمات، مشتریان و سفارش‌های فروشگاه حفظ شد.",
        };
        if ($state !== 'active') {
            $text .= "\n\n".ResellerBotState::icon($state).' وضعیت فعلی ربات: '.ResellerBotState::label($state);
        }

        $context->bot->sendMessage(
            text: $text,
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('🤖 مشاهدهٔ ربات', callback_data: "resbot:{$target->id}"))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'reseller:menu')),
        );
    }

    /** The tapping person's reseller record, when it is active — in the parent bot only. */
    private function activeReseller(BotUser $user): ?Reseller
    {
        $reseller = $user->reseller;

        return $reseller?->status === 'active' ? $reseller : null;
    }

    /**
     * One of the tapper's own live bots, or an alert and nulls. Scoped to the reseller, so a bot id
     * from someone else's message resolves to nothing.
     *
     * @return array{0: ?Reseller, 1: ?Tenant}
     */
    private function myBotOrAlert(BotContext $context, int $botId): array
    {
        $reseller = $this->activeReseller($context->user());
        if (! $reseller) {
            $context->bot->answerCallbackQuery(text: 'فقط نمایندگان فعال.', show_alert: true);

            return [null, null];
        }
        $bot = $reseller->liveBots()->whereKey($botId)->first();
        if (! $bot) {
            $context->bot->answerCallbackQuery(text: 'این ربات پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return [$reseller, null];
        }

        return [$reseller, $bot];
    }

    private function limitText(Reseller $reseller): string
    {
        return 'به سقف '.$reseller->maxBots().' ربات رسیده‌اید. برای ربات بیشتر با مدیر فروشگاه هماهنگ کنید.';
    }
}
