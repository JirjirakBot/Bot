<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Services\PricingService;
use App\Support\CustomServiceName;
use App\Support\LocationChange;
use App\Support\Num;
use App\Support\OfferCode;
use App\Support\Pager;
use App\Support\ResellerCatalog;
use App\Support\ResellerPricing;
use App\Support\Switches;
use App\Support\Ui;
use Illuminate\Support\Collection;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «💰 قیمت‌گذاری من» — what a reseller adds on top of the shop's prices for THEIR bot's customers.
 *
 * Every number here is a margin above what the parent charges, kept on the sub-bot's own tenant
 * (ResellerPricing) and applied only to this bot's customers. Nothing on these screens touches what
 * the shop charges the reseller: that cost is recomputed from the plan with the reseller as buyer, so
 * a margin typed here can raise a customer's price but never lower the reseller's own.
 *
 * The typed answers all arrive on one step, `rpset`, whose payload says which field it is — a panel
 * («pan:12»), and as the sections below are added, the others — so one handler does the guarding and
 * the parsing instead of one near-identical step per field.
 */
final class ResellerPricingScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->allowed($context)) {
            return;
        }
        $tenant = $context->tenant;
        $panelsSet = count(ResellerPricing::panelPercents($tenant));

        $context->bot->editMessageText(text: Ui::screen(
            '💰 قیمت‌گذاری من',
            'این‌جا مشخص می‌کنید مشتری‌های ربات شما چه مبلغی بالاتر از قیمت فروشگاه اصلی بپردازند. هزینهٔ شما از فروشگاه اصلی هیچ‌وقت تغییر نمی‌کند و تا چیزی تنظیم نکنید، قیمت‌ها همان قیمت فعلی است.',
            '',
            Ui::field('🖥', 'سرورهای دارای درصد فروش', $panelsSet === 0 ? 'ندارد' : Num::persian((string) $panelsSet)),
            Ui::field('🛍', 'سود سرویس‌های آماده', ResellerPricing::virtualDefault($tenant) > 0 ? self::percent(ResellerPricing::virtualDefault($tenant)).'٪' : 'ندارد'),
            Ui::field('🛠', 'تعرفهٔ سرویس دلخواه', ResellerPricing::customTariff($tenant) !== null ? 'تعرفهٔ خودتان' : 'تعرفهٔ فروشگاه'),
            Ui::field('📍', 'تغییر لوکیشن', ResellerPricing::locationTerms($tenant) === ['fee' => null, 'max' => null, 'window' => 0] ? 'مثل فروشگاه' : 'تنظیم خودتان'),
        ), reply_markup: InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🖥 درصد فروش هر سرور', callback_data: 'rprice:pan'))
            ->addRow(InlineKeyboardButton::make('🛍 سود سرویس‌های آماده', callback_data: 'rpvm:0'))
            ->addRow(InlineKeyboardButton::make('🛠 تعرفهٔ سرویس دلخواه', callback_data: 'rprice:ct'))
            ->addRow(InlineKeyboardButton::make('📍 هزینه و سقف تغییر لوکیشن', callback_data: 'rprice:lc'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:menu')));
        $context->bot->answerCallbackQuery();
    }

    /** The servers this bot sells, each with the percent the reseller adds on it. */
    public function panels(BotContext $context): void
    {
        if (! $this->allowed($context)) {
            return;
        }
        $kb = InlineKeyboardMarkup::make();
        $panels = app(ResellerCatalogScreen::class)->panels($context);
        foreach ($panels as $panel) {
            $percent = ResellerPricing::panelPercent($context->tenant, (int) $panel->id);
            $kb->addRow(InlineKeyboardButton::make(
                '🖥 '.Ui::label((string) $panel->name, 24).' · '.($percent > 0 ? '+'.self::percent($percent).'٪' : 'قیمت فروشگاه'),
                callback_data: "rpask:pan:{$panel->id}",
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rprice'));

        $context->bot->editMessageText(text: Ui::screen(
            '🖥 درصد فروش هر سرور',
            $panels->isEmpty()
                ? 'فروشگاه اصلی فعلاً سروری برای فروش ندارد.'
                : 'روی هر سرور بزنید و درصدی را که روی قیمت پلن‌های آن سرور اضافه می‌شود بفرستید. «۰» یعنی همان قیمت فروشگاه. قیمت نمایش‌داده‌شده به مشتری شما همین‌قدر بیشتر است و هزینهٔ شما تغییری نمی‌کند.',
        ), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * The virtual (digital) products this bot sells, with the percent each is sold with: its own, or
     * the default shown on top. Virtual products have no server, so this is where their margin lives.
     */
    public function virtual(BotContext $context, int $page = 0): void
    {
        if (! $this->allowed($context)) {
            return;
        }
        $all = $this->virtualPlans($context);
        $page = Pager::clamp($page, $all->count());
        $default = ResellerPricing::virtualDefault($context->tenant);
        $kb = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(
            '🛍 درصد پیش‌فرض همهٔ محصولات: '.($default > 0 ? self::percent($default).'٪' : 'ندارد'),
            callback_data: 'rpask:vmd:0',
            style: Ui::PRIMARY,
        ));
        foreach ($all->slice(Pager::offset($page), Pager::PER_PAGE) as $plan) {
            $own = ResellerPricing::virtualOwn($context->tenant, (int) $plan->id);
            $kb->addRow(InlineKeyboardButton::make(
                '📦 '.Ui::label((string) $plan->name, 22).' · '.($own === null ? 'پیش‌فرض' : ($own > 0 ? '+'.self::percent($own).'٪' : 'بدون سود')),
                callback_data: "rpask:vmp:{$plan->id}",
            ));
        }
        Pager::addNav($kb, $all->count(), $page, fn (int $p) => "rpvm:{$p}");
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rprice'));

        $context->bot->editMessageText(text: Ui::screen(
            '🛍 سود سرویس‌های آماده',
            $all->isEmpty()
                ? 'فروشگاه اصلی فعلاً سرویس آماده‌ای برای فروش ندارد.'
                : 'درصد پیش‌فرض روی همهٔ سرویس‌های آماده ربات شما اضافه می‌شود؛ برای هر محصول هم می‌توانید درصد جدا بگذارید. مشتری شما همین‌قدر بیشتر از قیمت فروشگاه می‌پردازد و هزینهٔ شما تغییری نمی‌کند.',
        ), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * «🛠 تعرفهٔ سرویس دلخواه» — the reseller's own per-GB and per-day rates for a custom build.
     *
     * Beside each rate sits what the same unit costs THEM, from the very formula the shop debits
     * (PricingService::customWholesale), so they price with the cost in front of them. A build is never
     * sold under that cost whatever rate is typed — see CustomServiceScreen::quoteFor.
     */
    public function customTariff(BotContext $context): void
    {
        if (! $this->allowed($context)) {
            return;
        }
        $tenant = $context->tenant;
        $tariff = ResellerPricing::customTariff($tenant);
        $perGb = ResellerPricing::customRate($tenant, 'gb');
        $perDay = ResellerPricing::customRate($tenant, 'day');

        $costs = [];
        if (($owner = Reseller::owning($tenant)) !== null) {
            $pricing = app(PricingService::class);
            $source = OfferCode::source($tenant);
            $costs[] = Ui::field('📊', 'هزینهٔ شما برای هر گیگ', Ui::toman($pricing->customWholesale($source, $owner, 1.0, 0, 0)));
            $costs[] = Ui::field('📅', 'هزینهٔ شما برای هر روز', Ui::toman($pricing->customWholesale($source, $owner, 0.0, 1, 0)));
        }

        $kb = InlineKeyboardMarkup::make()
            ->addRow(Switches::button($tenant, 'custom_service', CustomServiceName::of($tenant).' برای مشتری'))
            ->addRow(InlineKeyboardButton::make('📊 قیمت هر گیگ: '.($perGb > 0 ? Ui::toman($perGb) : 'تنظیم نشده'), callback_data: 'rpask:ctg:0'))
            ->addRow(InlineKeyboardButton::make('📅 قیمت هر روز: '.($perDay > 0 ? Ui::toman($perDay) : 'تنظیم نشده'), callback_data: 'rpask:ctd:0'));
        if ($perGb > 0 || $perDay > 0) {
            $kb->addRow(InlineKeyboardButton::make('↩️ برگشت به تعرفهٔ فروشگاه', callback_data: 'rpclr:ct:0'));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rprice'));

        $context->bot->editMessageText(text: Ui::screen(
            '🛠 تعرفهٔ سرویس دلخواه',
            'با تعرفهٔ خودتان، مشتری‌های ربات شما سرویس دلخواه را فقط با قیمت شما می‌بینند. تا هر دو قیمت را نگذارید، تعرفهٔ فروشگاه اصلی اعمال می‌شود.',
            'اگر قیمتی از هزینهٔ خودتان کمتر شود، به‌اندازهٔ هزینهٔ شما حساب می‌شود.',
            '',
            ...[...$costs, Ui::field('🏷', 'وضعیت', $tariff !== null ? '🟢 تعرفهٔ شما' : 'تعرفهٔ فروشگاه')],
        ), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** «↩️ برگشت به تعرفهٔ فروشگاه» — both rates cleared; the shop's tiers price custom builds again. */
    public function clearTariff(BotContext $context): void
    {
        if (! $this->allowed($context)) {
            return;
        }
        $this->wizard->disarm($context->user());
        ResellerPricing::clearCustomTariff($context->tenant);
        $this->customTariff($context);
    }

    /**
     * «📍 هزینه و سقف تغییر لوکیشن» — the fee a customer pays to move a service, and how many moves they
     * get (over all time, or per period). Left alone, both are the shop's.
     *
     * The fee cannot go under what the shop's fee comes to for this reseller (LocationChange::
     * resellerFloor), the same rate any other add-on of theirs is wholesaled at.
     */
    public function locationChange(BotContext $context): void
    {
        if (! $this->allowed($context)) {
            return;
        }
        $tenant = $context->tenant;
        $own = ResellerPricing::locationTerms($tenant);
        $policy = LocationChange::policyFor($tenant);
        $shopFee = LocationChange::policyFor(OfferCode::source($tenant))['fee'];
        $floor = LocationChange::resellerFloor($tenant, $shopFee);
        $shopMax = LocationChange::policyFor(OfferCode::source($tenant))['max'];
        $capped = $shopMax > 0 && $own['max'] !== null && $own['max'] !== $policy['max'];

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🧩 هزینهٔ تغییر لوکیشن: '.($own['fee'] !== null ? Ui::toman($policy['fee']) : 'مثل فروشگاه'), callback_data: 'rpask:lcf:0'))
            ->addRow(InlineKeyboardButton::make('🔁 سقف تغییر: '.self::limitLabel($policy), callback_data: 'rpask:lcn:0'));
        if ($own['max'] !== null && $own['max'] > 0) {
            $kb->addRow(InlineKeyboardButton::make('🗓 دورهٔ سقف: '.($own['window'] > 0 ? Num::persian((string) $own['window']).' روز' : 'کل عمر سرویس'), callback_data: 'rpask:lcw:0'));
        }
        if ($own !== ['fee' => null, 'max' => null, 'window' => 0]) {
            $kb->addRow(InlineKeyboardButton::make('↩️ برگشت به تنظیم فروشگاه', callback_data: 'rpclr:lc:0'));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rprice'));

        $context->bot->editMessageText(text: Ui::screen(
            '📍 هزینه و سقف تغییر لوکیشن',
            $policy['enabled']
                ? 'هزینه و سقفی که مشتری‌های ربات شما برای تغییر لوکیشن می‌بینند. تا چیزی نگذارید، همان تنظیم فروشگاه اصلی است.'
                : '⚠️ فروشگاه اصلی تغییر لوکیشن را خاموش کرده است؛ تا آن‌جا روشن نشود مشتری‌های شما هم آن را نمی‌بینند.',
            '',
            Ui::field('🏬', 'هزینهٔ فروشگاه اصلی', Ui::toman($shopFee)),
            Ui::field('💳', 'کمترین هزینه‌ای که می‌توانید بگذارید', Ui::toman($floor)),
            Ui::field('🧩', 'هزینهٔ فعلی برای مشتری', Ui::toman($policy['fee'])),
            Ui::field('🔁', 'سقف فعلی', self::limitLabel($policy)),
            ...($shopMax > 0 ? [Ui::field('🏬', 'سقف فروشگاه اصلی', Num::persian((string) $shopMax).' بار')] : []),
            ...($capped ? ['⚠️ عددی که گذاشته‌اید از سقف فروشگاه اصلی بیشتر است؛ سقف فروشگاه اعمال می‌شود. فقط می‌توانید سقف را سخت‌گیرانه‌تر کنید.'] : []),
        ), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** «↩️ برگشت به تنظیم فروشگاه» — the shop's fee and limit apply again. */
    public function clearLocation(BotContext $context): void
    {
        if (! $this->allowed($context)) {
            return;
        }
        $this->wizard->disarm($context->user());
        ResellerPricing::clearLocationTerms($context->tenant);
        $this->locationChange($context);
    }

    /** @param  array{max:int, window?:int}  $policy */
    private static function limitLabel(array $policy): string
    {
        if ($policy['max'] <= 0) {
            return 'نامحدود';
        }

        return Num::persian((string) $policy['max']).' بار'.(($policy['window'] ?? 0) > 0 ? ' در هر '.Num::persian((string) $policy['window']).' روز' : ' برای هر سرویس');
    }

    /** «↩️ همان درصد پیش‌فرض» — one product goes back to following the default. */
    public function clearOwn(BotContext $context, int $planId): void
    {
        if (! $this->allowed($context)) {
            return;
        }
        $this->wizard->disarm($context->user());
        ResellerPricing::setVirtualOwn($context->tenant, $planId, null);
        $this->virtual($context);
    }

    /** @return Collection<int, Plan> */
    private function virtualPlans(BotContext $context): Collection
    {
        return OfferCode::source($context->tenant)->plans()
            ->where('is_manual', true)->where('is_active', true)->where('visibility', 'public')
            ->orderBy('sort_order')->orderBy('id')->get()
            ->reject(fn (Plan $plan) => ResellerCatalog::isHidden($context->tenant, (int) $plan->id))->values();
    }

    public function askField(BotContext $context, string $kind, int $id): void
    {
        if (! $this->allowed($context)) {
            return;
        }
        $user = $context->user();

        if ($kind === 'pan' && ($panel = $this->panelOf($context, $id))) {
            $now = ResellerPricing::panelPercent($context->tenant, $id);
            $this->ask($context, $user, "rpset:pan:{$id}", '🖥 «'.Ui::label((string) $panel->name, 30).'»'
                ."\nدرصدی که روی قیمت این سرور اضافه شود را بفرستید (۰ تا ".Num::persian((string) ResellerPricing::MAX_PERCENT).'، «۰» = قیمت فروشگاه).'
                .($now > 0 ? "\nمقدار فعلی: ".self::percent($now).'٪' : ''), edit: true);

            return;
        }

        if ($kind === 'vmd') {
            $now = ResellerPricing::virtualDefault($context->tenant);
            $this->ask($context, $user, 'rpset:vmd', "🛍 درصد پیش‌فرض سرویس‌های آماده\nدرصدی که روی قیمت همهٔ سرویس‌های آماده ربات شما اضافه شود را بفرستید (۰ تا ".Num::persian((string) ResellerPricing::MAX_PERCENT).'، «۰» = قیمت فروشگاه).'
                .($now > 0 ? "\nمقدار فعلی: ".self::percent($now).'٪' : ''), edit: true);

            return;
        }

        if ($kind === 'vmp' && ($plan = $this->virtualPlans($context)->firstWhere('id', $id))) {
            $own = ResellerPricing::virtualOwn($context->tenant, $id);
            $this->ask($context, $user, "rpset:vmp:{$id}", '📦 «'.Ui::label((string) $plan->name, 30).'»'
                ."\nدرصدی که فقط روی این محصول اضافه شود را بفرستید (۰ تا ".Num::persian((string) ResellerPricing::MAX_PERCENT).'، «۰» = بدون سود).'
                .($own !== null ? "\nمقدار فعلی: ".self::percent($own).'٪' : "\nفعلاً از درصد پیش‌فرض پیروی می‌کند."), edit: true,
                extraRows: $own !== null ? [[InlineKeyboardButton::make('↩️ همان درصد پیش‌فرض', callback_data: "rpclr:vmp:{$id}")]] : []);

            return;
        }

        if ($kind === 'ctg' || $kind === 'ctd') {
            $now = ResellerPricing::customRate($context->tenant, $kind === 'ctg' ? 'gb' : 'day');
            $this->ask($context, $user, "rpset:{$kind}", ($kind === 'ctg' ? '📊 قیمت هر گیگ' : '📅 قیمت هر روز').' در سرویس دلخواه'
                ."\nمبلغ را به تومان بفرستید."
                .($now > 0 ? "\nمقدار فعلی: ".Ui::toman($now) : ''), edit: true);

            return;
        }

        if (in_array($kind, ['lcf', 'lcn', 'lcw'], true)) {
            $own = ResellerPricing::locationTerms($context->tenant);
            if ($kind === 'lcw' && ($own['max'] === null || $own['max'] < 1)) {
                $context->bot->answerCallbackQuery(text: 'اول سقف تغییر را بگذارید؛ دوره فقط برای سقف خودتان معنا دارد.', show_alert: true);

                return;
            }
            $this->ask($context, $user, "rpset:{$kind}", match ($kind) {
                'lcf' => '🧩 هزینهٔ تغییر لوکیشن'."\nمبلغ را به تومان بفرستید (۰ = رایگان). کمتر از ".Ui::toman(LocationChange::resellerFloor($context->tenant, LocationChange::policyFor(OfferCode::source($context->tenant))['fee'])).' ممکن نیست.',
                'lcn' => '🔁 سقف تغییر لوکیشن'."\nحداکثر چند بار؟ (۰ = نامحدود)"
                    .(($shopMax = LocationChange::policyFor(OfferCode::source($context->tenant))['max']) > 0 ? "\nسقف فروشگاه اصلی ".Num::persian((string) $shopMax).' بار است و بیشتر از آن ممکن نیست.' : ''),
                default => '🗓 دورهٔ سقف'."\nسقف در چند روز شمرده شود؟ (۰ = در کل عمر سرویس، حداکثر ".Num::persian((string) ResellerPricing::MAX_WINDOW_DAYS).' روز)',
            }, edit: true);

            return;
        }

        $context->bot->answerCallbackQuery(text: 'این دکمه از یک پیام قدیمی است. صفحه را دوباره باز کنید.', show_alert: true);
    }

    /** TextRouter: 'rpset' (KEYED) — «pan:12» says which field the answer is for. */
    public function save(BotContext $context, BotUser $admin, string $payload, string $text): void
    {
        // The step outlives the role that armed it (see WizardStepSafetyTest), so it is re-asked who
        // is typing, and in which bot, before anything is written.
        if (! ResellerPricing::appliesTo($context->tenant) || ! $this->guards->hasScope($context->tenant, (int) $admin->telegram_id, null)) {
            return;
        }
        [$kind, $id] = array_pad(explode(':', $payload, 2), 2, '');

        if ($kind === 'pan' && ctype_digit($id) && $this->panelOf($context, (int) $id)) {
            $percent = Num::decimalOrNull($text);
            if ($percent === null || $percent > ResellerPricing::MAX_PERCENT) {
                $this->reask($context, $admin, "rpset:{$payload}", '❌ فقط یک عدد بین ۰ تا '.Num::persian((string) ResellerPricing::MAX_PERCENT).' بفرستید:');

                return;
            }
            ResellerPricing::setPanelPercent($context->tenant, (int) $id, $percent);
            $context->bot->sendMessage(
                text: $percent > 0 ? '✅ از این به بعد مشتری‌های شما برای این سرور '.self::percent($percent).'٪ بیشتر از قیمت فروشگاه می‌پردازند.' : '✅ این سرور دوباره با قیمت فروشگاه فروخته می‌شود.',
                reply_markup: $this->backTo('rprice:pan', '🔙 بازگشت'),
            );

            return;
        }

        if (($kind === 'vmd' || ($kind === 'vmp' && ctype_digit($id) && $this->virtualPlans($context)->contains('id', (int) $id)))) {
            $percent = Num::decimalOrNull($text);
            if ($percent === null || $percent > ResellerPricing::MAX_PERCENT) {
                $this->reask($context, $admin, "rpset:{$payload}", '❌ فقط یک عدد بین ۰ تا '.Num::persian((string) ResellerPricing::MAX_PERCENT).' بفرستید:');

                return;
            }
            $kind === 'vmd'
                ? ResellerPricing::setVirtualDefault($context->tenant, $percent)
                : ResellerPricing::setVirtualOwn($context->tenant, (int) $id, $percent);
            $context->bot->sendMessage(
                text: $percent > 0 ? '✅ مشتری‌های شما '.self::percent($percent).'٪ بیشتر از قیمت فروشگاه می‌پردازند.' : '✅ این‌جا دیگر سودی روی قیمت فروشگاه اضافه نمی‌شود.',
                reply_markup: $this->backTo('rpvm:0', '🔙 بازگشت'),
            );

            return;
        }

        if ($kind === 'ctg' || $kind === 'ctd') {
            $toman = Num::wholeOrNull($text);
            if ($toman === null || $toman < 1 || $toman > ResellerPricing::MAX_RATE) {
                $this->reask($context, $admin, "rpset:{$kind}", '❌ فقط یک عدد صحیح (تومان) بفرستید:');

                return;
            }
            ResellerPricing::setCustomRate($context->tenant, $kind === 'ctg' ? 'gb' : 'day', $toman);
            $context->bot->sendMessage(text: '✅ ذخیره شد.', reply_markup: $this->backTo('rprice:ct', '🔙 بازگشت'));

            return;
        }

        if (in_array($kind, ['lcf', 'lcn', 'lcw'], true)) {
            $number = Num::wholeOrNull($text);
            $max = match ($kind) {
                'lcf' => ResellerPricing::MAX_RATE,
                'lcn' => 1000,
                default => ResellerPricing::MAX_WINDOW_DAYS,
            };
            if ($number === null || $number > $max) {
                $this->reask($context, $admin, "rpset:{$kind}", '❌ فقط یک عدد صحیح (۰ تا '.Num::persian((string) $max).') بفرستید:');

                return;
            }
            if ($kind === 'lcf') {
                $floor = LocationChange::resellerFloor($context->tenant, LocationChange::policyFor(OfferCode::source($context->tenant))['fee']);
                if ($number < $floor) {
                    $this->reask($context, $admin, 'rpset:lcf', '❌ هزینه نمی‌تواند از '.Ui::toman($floor).' کمتر باشد. عدد دیگری بفرستید:');

                    return;
                }
                ResellerPricing::setLocationFee($context->tenant, $number);
            } elseif ($kind === 'lcn') {
                ResellerPricing::setLocationMax($context->tenant, $number);
                if ($number === 0) {
                    ResellerPricing::setLocationWindow($context->tenant, 0);
                }
            } elseif (ResellerPricing::locationTerms($context->tenant)['max'] > 0) {
                ResellerPricing::setLocationWindow($context->tenant, $number);
            }
            $context->bot->sendMessage(text: '✅ ذخیره شد.', reply_markup: $this->backTo('rprice:lc', '🔙 بازگشت'));

            return;
        }

        $context->bot->sendMessage(text: 'این مرحله دیگر معتبر نیست.', reply_markup: $this->backTo('rprice', '🔙 بازگشت'));
    }

    /** A server this sub-bot actually sells — the id comes from callback data and is never trusted. */
    private function panelOf(BotContext $context, int $id): ?Panel
    {
        return app(ResellerCatalogScreen::class)->panels($context)->firstWhere('id', $id);
    }

    private static function percent(float $percent): string
    {
        return Num::persian((string) (fmod($percent, 1.0) == 0.0 ? (int) $percent : $percent));
    }

    private function allowed(BotContext $context): bool
    {
        if (! ResellerPricing::appliesTo($context->tenant)) {
            $context->bot->answerCallbackQuery(text: 'این بخش مخصوص ربات نماینده است.', show_alert: true);

            return false;
        }

        return $this->requireAdmin($context);
    }
}
