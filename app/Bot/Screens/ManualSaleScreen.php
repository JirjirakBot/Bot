<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Concerns\TenantScope;
use App\Models\ManualConfig;
use App\Models\Order;
use App\Models\Plan;
use App\Models\PlanField;
use App\Models\Tenant;
use App\Services\PricingService;
use App\Support\AdminNav;
use App\Support\ButtonColor;
use App\Support\CategoryTree;
use App\Support\CopyButton;
use App\Support\CustomerNotice;
use App\Support\ForeignPrice;
use App\Support\FormAnswers;
use App\Support\InfoBlocks;
use App\Support\Jalali;
use App\Support\MainMenuLayout;
use App\Support\Num;
use App\Support\Pager;
use App\Support\PaymentKeyboard;
use App\Support\PlanLabel;
use App\Support\PlanStock;
use App\Support\PriceBreakdown;
use App\Support\ProductKind;
use App\Support\ProductShelf;
use App\Support\ResellerCatalog;
use App\Support\Switches;
use App\Support\TelegramSender;
use App\Support\Ui;
use App\Support\When;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Manual sales — selling hand-entered configs from a finite pool.
 *
 * The first wizard-bearing domain to move onto the Stage 2 kernel. Everything this class needs
 * arrives in the constructor — Guards to decide who may be here, StepRenderer to ask a question,
 * WizardState to read the answer.
 *
 * A product here is always a stock pool: the seller stocks ready configs (one by one, or in bulk),
 * and every purchase claims one of them.
 */
class ManualSaleScreen extends BotScreen
{
    /**
     * Name, price (Toman), duration. Named so the prompts cannot disagree about the total.
     *
     * There is no volume step: a ready product has none by default, and a pool of capped configs can
     * still set one from «⚙️ مدت و حجم» on the product's own card.
     */
    private const STEPS = 3;

    /** `plans.duration_days` is an unsigned SMALLINT: anything past this wraps rather than saves. */
    private const MAX_DAYS = 3650;

    public function index(BotContext $context, int $page = 0): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }

        $tenant = $context->tenant;
        $query = $tenant->plans()->where('is_manual', true);
        $total = (clone $query)->count();
        $page = min(max(0, $page), max(0, (int) ceil($total / 12) - 1));
        $plans = $query->withCount([
            'manualConfigs as available_count' => fn ($q) => $q->whereNull('sold_at'),
        ])->orderBy('sort_order')->orderBy('id')->offset($page * 12)->limit(12)->get();

        // Each row says, before it is opened, whether a customer can buy it right now — the question
        // a seller whose product «doesn't sell» is actually asking, answered on the list.
        $blocked = 0;
        $keyboard = new InlineKeyboardMarkup;
        $rows = [];
        foreach ($plans as $plan) {
            [$icon, $sellable] = $this->rowState($plan);
            $blocked += $sellable ? 0 : 1;
            $rows[] = [$plan->id, "{$icon} {$plan->name}", (ForeignPrice::isForeign($plan) ? '💵 ' : '')
                .number_format($plan->price_retail).' ت'." · {$plan->available_count} عدد"];
        }
        // A phone cuts a button wider than itself, and the first thing lost is the name the seller is
        // looking for (ProductShelf). Then the button keeps the name and the message holds the rest.
        $details = [];
        $wide = array_filter($rows, fn (array $r) => ProductShelf::width("{$r[1]} · {$r[2]}") > ProductShelf::FITS) !== [];
        foreach ($rows as [$id, $name, $facts]) {
            $keyboard->addRow(new InlineKeyboardButton($wide ? $name : "{$name} · {$facts}", callback_data: "manualp:{$id}"));
            if ($wide) {
                $details[] = PlanLabel::RLM.$name.PlanLabel::RLM.' | '.PlanLabel::RLM.$facts;
            }
        }

        if ($total > 12) {
            $nav = [];
            if ($page > 0) {
                $nav[] = new InlineKeyboardButton('◀️', callback_data: sprintf('manualpage:%d', $page - 1));
            }
            $nav[] = Ui::inert(Num::persian(($page + 1).'/'.(int) ceil($total / 12)));
            if (($page + 1) * 12 < $total) {
                $nav[] = new InlineKeyboardButton('▶️', callback_data: sprintf('manualpage:%d', $page + 1));
            }
            $keyboard->addRow(...$nav);
        }
        $keyboard->addRow(new InlineKeyboardButton('➕ محصول جدید', callback_data: 'manualnew', style: Ui::CONFIRM));
        // Categories hold ready products as well as VPN plans, so they are linked from here too. They are
        // the shop owner's screen; a reseller's bot has none.
        $keyboard->addRow(...array_filter([
            $tenant->type !== 'reseller' ? new InlineKeyboardButton('📂 دسته‌بندی‌ها', callback_data: 'admin:cats') : null,
            new InlineKeyboardButton('⚙️ تنظیمات', callback_data: 'vssettings'),
        ]))
            ->addRow(AdminNav::sectionBack($tenant, 'admin:vpn'));

        $lines = $plans->isEmpty()
            ? [
                'اینجا کانفیگ‌های آمادهٔ انبار را می‌فروشید؛ موردها را از قبل می‌ریزید و هر خرید یکی را فوری تحویل می‌گیرد.',
                '',
                'با «➕ محصول جدید» شروع کنید؛ قدم‌به‌قدم می‌پرسد.',
            ]
            : array_merge(
                ['📦 موجودی انبار · ⛔️ قابل خرید نیست · ⏸ غیرفعال'],
                $blocked > 0
                    ? ['', '⚠️ '.Num::persian((string) $blocked).' محصول الان برای مشتری قابل خرید نیست؛ رویش بزنید تا دلیلش را ببینید.']
                    : [],
                $details !== [] ? ['', ...$details] : [],
            );

        $context->bot->editMessageText(
            text: Ui::screen('🛍 سرویس‌های آماده', ...$lines),
            reply_markup: $keyboard,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * The one switch «⚙️ تنظیمات» flips through its own callback (settingsToggle()), and the label it
     * wears. The shelf's other switches are ordinary `admin:toggle:` buttons, which
     * SettingsScreen::returnAfterToggle already brings back here; this one's `admin:toggle:` belongs
     * to the main-menu editor, where it returns instead.
     */
    private const SETTINGS_SWITCHES = [
        MainMenuLayout::STORE_IN_BUY => 'نمایش در «خرید سرویس» هم',
    ];

    /**
     * «⚙️ تنظیمات» — every setting of the ready-config shelf in one place: its main-menu button, and
     * how stock reads on the shelf. Each toggle flips and comes back here, so the seller is never
     * sent off to the screen a switch used to live on.
     */
    public function settings(BotContext $context, ?string $notice = null): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }

        $tenant = $context->tenant;
        $menuOn = MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant), 'store');
        $flag = fn (string $key) => Switches::flag(Switches::enabled($tenant, $key), self::SETTINGS_SWITCHES[$key], "vstoggle:{$key}");

        $keyboard = new InlineKeyboardMarkup;
        // The menu's switches belong to the `settings` scope, not `catalog`: drawn for an admin who
        // holds it, rather than shown to one who would only get «دسترسی ندارید» back from the tap.
        if ($this->guards->hasScope($tenant, (int) $context->telegramId(), 'settings')) {
            // On or off, here. It used to open the whole main-menu editor — rows, colours, moves —
            // for what is a yes/no question about one button.
            $keyboard->addRow(Switches::flag($menuOn, 'دکمهٔ «'.MainMenuLayout::BUTTONS['store'].'» در منوی اصلی', 'vsmenubtn'));
            // Only meaningful while that door exists: with it off, the shelf is always in «خرید سرویس»
            // (MainMenuLayout::storeInBuy), and a switch that changes nothing is a switch that lies.
            if ($menuOn) {
                $keyboard->addRow($flag(MainMenuLayout::STORE_IN_BUY));
            }
        }
        $keyboard
            // How limited stock reads in the customer's buy menu — a seller asked for it out of the
            // button («موجودی رو اگر نمایش نده خیلی بهتره»), and for sold-out products off it entirely.
            ->addRow(
                Switches::button($tenant, PlanStock::SCARCITY_SWITCH, 'نمایش «🔥 تعداد کم»'),
                Switches::button($tenant, PlanStock::SOLDOUT_SWITCH, 'نمایش ناموجودها'),
            )
            ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:manual'));

        $context->bot->editMessageText(
            text: Ui::screen('⚙️ تنظیمات سرویس‌های آماده', ...array_values(array_filter([
                $notice,
                $notice !== null ? '' : null,
                '«نمایش در خرید سرویس هم» یعنی محصولات علاوه بر دکمهٔ منوی اصلی، داخل «🛒 خرید سرویس» هم دیده شوند.',
            ], fn ($line) => $line !== null))),
            reply_markup: $keyboard,
        );
        $context->bot->answerCallbackQuery();
    }

    /** One of SETTINGS_SWITCHES, flipped exactly as its own screen flips it, then this screen again. */
    public function settingsToggle(BotContext $context, string $key): void
    {
        $settings = app(SettingsScreen::class);
        if (! isset(self::SETTINGS_SWITCHES[$key]) || ! $this->requireAdmin($context, $settings->scopeFor($key))) {
            if (! isset(self::SETTINGS_SWITCHES[$key])) {
                $context->bot->answerCallbackQuery(text: 'نامعتبر', show_alert: true);
            }

            return;
        }

        $settings->applyToggle($context, $key);
        $context->tenant->refresh();
        $this->settings($context);
    }

    /** «دکمهٔ … در منوی اصلی» — the shelf's door on the main menu, on or off, without the menu editor. */
    public function toggleMenuButton(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        $visible = app(MainMenuScreen::class)->flipVisibility($context, 'store');
        $context->tenant->refresh();
        $this->settings($context, $visible
            ? '✅ دکمه در منوی اصلی روشن شد. فقط وقتی دیده می‌شود که دست‌کم یک محصول قابل‌فروش داشته باشید.'
            : '✅ دکمه از منوی اصلی برداشته شد؛ محصولات همچنان داخل «🛒 خرید سرویس» هستند.');
    }

    /**
     * The icon a product's row wears on the list, and whether a customer can buy it now.
     *
     * @return array{0:string, 1:bool}
     */
    private function rowState(Plan $plan): array
    {
        if (! $plan->is_active) {
            return ['⏸', false];
        }

        return ManualConfig::where('plan_id', $plan->id)->sellable($plan)->exists() ? ['📦', true] : ['⛔️', false];
    }

    // ── creating a product ───────────────────────────────────────────────

    public function newProduct(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }

        $categories = $context->tenant->categories()->orderBy('sort_order')->orderBy('id')->take(60)->get();
        if ($categories->isEmpty()) {
            $context->bot->editMessageText(
                text: 'ابتدا یک دسته‌بندی بسازید.',
                reply_markup: $this->backTo('admin:manual'),
            );
            $context->bot->answerCallbackQuery();

            return;
        }

        // Drawn as the tree, not as a flat list. Once a shop has «اپلیکیشن‌ها» holding «نت‌فلیکس», the
        // two read identically side by side — and picking the group instead of the brand puts the
        // product one level higher than the seller meant, which they discover from the storefront.
        $keyboard = new InlineKeyboardMarkup;
        foreach (CategoryTree::rows($categories) as [$category, $nested]) {
            $keyboard->addRow(new InlineKeyboardButton(
                CategoryTree::label($category, $nested),
                callback_data: "mnewcat:{$category->id}",
            ));
        }

        $keyboard->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:manual'));

        $context->bot->editMessageText(
            text: Ui::screen('🛍 محصول جدید',
                'در کدام دسته نمایش داده شود؟',
                '🛍 دسته‌ای که فقط سرویس آماده دارد · 🌐 دستهٔ پلن‌های VPN',
            ),
            reply_markup: $keyboard,
        );
        $context->bot->answerCallbackQuery();
    }

    public function pickCategory(BotContext $context, int $categoryId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        // The id arrives in callback data, so this clause is the only thing scoping it to the shop.
        if (! $context->tenant->categories()->whereKey($categoryId)->exists()) {
            $context->bot->answerCallbackQuery(text: 'دسته نامعتبر.', show_alert: true);

            return;
        }

        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['manual_wizard' => ['cat' => $categoryId]])]);

        $this->ask(
            $context,
            $admin->fresh() ?? $admin,
            'manualname',
            "🛍 محصول جدید\nنام محصول را بفرستید — همان چیزی که مشتری روی دکمه می‌بیند (مثلاً «اشتراک یک ماهه Netflix»):",
            1,
            self::STEPS,
            edit: true,
        );
    }

    public function saveName(BotContext $context, BotUser $admin, string $input): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $name = trim($input);
        if ($name === '') {
            $this->wizard->arm($admin, 'manualname');
            $context->bot->sendMessage(
                text: 'نام خالی است. دوباره بفرستید:',
                reply_markup: $this->stepKeyboard($admin),
            );

            return;
        }

        $wizard = array_merge($admin->meta['manual_wizard'] ?? [], ['name' => Ui::label($name)]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['manual_wizard' => $wizard])]);

        $this->ask(
            $context,
            $admin->fresh() ?? $admin,
            'manualprice',
            "🛍 محصول جدید\nنام: {$wizard['name']}\n\nقیمت (تومان) را بفرستید:",
            2,
            self::STEPS,
        );
    }

    /** One of THIS shop's manual products, refused politely otherwise. */
    private function manualPlan(BotContext $context, int $planId): ?Plan
    {
        $plan = $context->tenant->plans()->where('is_manual', true)->find($planId);

        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'محصول یافت نشد.', show_alert: true);
        }

        return $plan;
    }

    public function savePrice(BotContext $context, BotUser $admin, string $input): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $wizard = $admin->meta['manual_wizard'] ?? [];
        if (! $this->hasAnswers($context, $wizard, [])) {
            return;
        }

        // «12$» typed here used to be read as twelve Toman (Num::intOrNull strips every non-digit),
        // which publishes a hand-entered pool at no charge. Ready configs are Toman-only: say so.
        if (ForeignPrice::marksDollars($input)) {
            $this->wizard->arm($admin, 'manualprice');
            $context->bot->sendMessage(
                text: '❌ قیمت سرویس‌های آماده فقط به تومان است. قیمت را به تومان بفرستید:',
                reply_markup: $this->stepKeyboard($admin),
            );

            return;
        }

        // A non-numeric price used to become 0, publishing a product that gives its whole
        // hand-entered pool away — and unlike a mispriced panel plan, every config drained that way is
        // gone. Num::intOrNull tells «typed zero» from «typed no number».
        $price = Num::intOrNull($input);
        if ($price === null) {
            $this->wizard->arm($admin, 'manualprice');
            $context->bot->sendMessage(
                text: '❌ این یک عدد نیست. قیمت را با رقم بفرستید:',
                reply_markup: $this->stepKeyboard($admin),
            );

            return;
        }

        $wizard = array_merge($wizard, ['price' => max(0, $price)]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['manual_wizard' => $wizard])]);

        $this->askDays($context, $admin->fresh() ?? $admin, $wizard);
    }

    /**
     * The validity step; it echoes the accepted Toman price back.
     */
    private function askDays(BotContext $context, BotUser $admin, array $wizard): void
    {
        $this->ask(
            $context,
            $admin,
            'manualdays',
            "🛍 محصول جدید\nنام: {$wizard['name']}\n"
                .'💰 قیمت: '.Ui::toman((int) ($wizard['price'] ?? 0))."\n\n"
                ."هر مورد چند روز اعتبار دارد؟ عدد روز را بفرستید.\n"
                ."همین عدد روی کارت سرویس مشتری نوشته می‌شود و یادآوری انقضا از روی آن فرستاده می‌شود.\n"
                .'اگر تاریخ انقضا ندارد، ۰ بفرستید (بدون انقضا):',
            3,
            self::STEPS,
        );
    }

    /**
     * How long a config out of this pool lasts — the step this wizard did not have.
     *
     * `duration_days` was hard-coded to 30 with a comment saying «nominal; the raw config defines the
     * real limits», and that was only ever half true. The bot writes `accounts.expires_at` from this
     * number, so it is what the customer is shown, what the expiry reminders fire on and what the
     * grace/renew crons act on — a seller selling year-long configs had every one of them reported as
     * expiring in a month, and one selling week-long codes had them still advertised as live for
     * three weeks after they died. «تو بخش فروش دستی تنظیمات زمان نداره برای فروش کانفیگ‌ها.»
     *
     * Zero is «no expiry», which is genuinely what some pooled configs are, and it lands as a real 0
     * (the column is not nullable) — which provisionManual already reads as «no expires_at».
     */
    public function saveDays(BotContext $context, BotUser $admin, string $input): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $wizard = $admin->meta['manual_wizard'] ?? [];
        if (! $this->hasAnswers($context, $wizard, ['price'])) {
            return;
        }

        $days = Num::intOrNull($input);
        if ($days === null) {
            $this->wizard->arm($admin, 'manualdays');
            $context->bot->sendMessage(
                text: '❌ این یک عدد نیست. تعداد روز را با رقم بفرستید (۰ = بدون انقضا):',
                reply_markup: $this->stepKeyboard($admin),
            );

            return;
        }

        $wizard = array_merge($wizard, ['days' => max(0, min(self::MAX_DAYS, $days))]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['manual_wizard' => $wizard])]);

        $this->store($context, $admin->fresh() ?? $admin, $wizard);
    }

    /**
     * The product exists.
     *
     * No volume: a product has none, and a shop that genuinely sells capped configs out of a pool
     * can still set one from «📊 حجم» on the product's own card — where the question is optional
     * rather than a step every seller of gift cards has to answer with a made-up zero.
     */
    private function store(BotContext $context, BotUser $admin, array $wizard): void
    {
        $plan = Plan::create([
            'tenant_id' => $context->tenant->id,
            'category_id' => (int) $wizard['cat'],
            'name' => $wizard['name'],
            'duration_days' => (int) $wizard['days'],
            'data_limit_gb' => null,   // null = unlimited, as everywhere else
            'protocols' => ['manual'],
            // Ready configs are priced in Toman only.
            'price_retail' => (int) $wizard['price'],
            'visibility' => 'public',
            'is_active' => true,
            'is_manual' => true,
            // What this row IS: `kind` is what the buyer's card and the buy menu branch on, and a
            // pool that reached them wearing the VPN card showed «مصرف ۰ گیگ» over a credential
            // nobody can measure.
            'kind' => ProductKind::PRODUCT,
        ]);

        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);

        // The last message says what happens NEXT: a pool product cannot be bought until it is stocked.
        $context->bot->sendMessage(
            text: Ui::screen('✅ محصول «'.$plan->name.'» ساخته شد',
                rtrim(self::shapeLine($plan)),
                '',
                '📦 قدم بعد: موردهای آماده را به انبارش اضافه کنید. تا انبار خالی است مشتری «⛔️ ناموجود» می‌بیند و نمی‌تواند بخرد.',
            ),
            reply_markup: new InlineKeyboardMarkup()
                ->addRow(
                    new InlineKeyboardButton('➕ افزودن مورد', callback_data: "manualadd:{$plan->id}"),
                    new InlineKeyboardButton('📥 افزودن گروهی', callback_data: "manualbulk:{$plan->id}"),
                )
                ->addRow(new InlineKeyboardButton('📋 مدیریت محصول', callback_data: "manualp:{$plan->id}")),
        );
    }

    /**
     * The steps after the price share one guard: a torn wizard bag publishes nothing.
     *
     * `array_key_exists`, not `empty`: every answer this checks for can legitimately be zero — a free
     * product, a config with no expiry — and «typed zero» has to stay distinguishable from «never got
     * that far», which is the same distinction Num::intOrNull exists for one line down.
     *
     * Same message as the price step's, because it is the same situation — an `awaiting` that
     * outlived its conversation — and a seller should not have to learn two names for it.
     *
     * @param  array<string, mixed>  $wizard
     * @param  list<string>  $answers  the earlier steps this one reads
     */
    private function hasAnswers(BotContext $context, array $wizard, array $answers): bool
    {
        $torn = empty($wizard['name']) || empty($wizard['cat']);
        foreach ($answers as $key) {
            $torn = $torn || ! array_key_exists($key, $wizard);
        }

        if (! $torn) {
            return true;
        }

        $context->bot->sendMessage(
            text: 'نشست منقضی شد. دوباره از «🛍 سرویس‌های آماده» شروع کنید.',
            reply_markup: $this->backTo('admin:manual'),
        );

        return false;
    }

    /**
     * «📅 مدت: ۳۰ روز» / «📊 حجم: ۵۰ گیگ» — only what this product actually has, each line ending in
     * a newline, or nothing.
     *
     * A volume the seller never set used to print as «حجم: نامحدود», which on a subscription account or a
     * gift card is a claim about something it does not have — and the same word reached the buyer's
     * button. Most ready products have neither; a pool of VPN configs may have both.
     */
    private static function shapeLine(Plan $plan): string
    {
        $lines = '';
        if ($plan->hasExpiry()) {
            $lines .= Ui::field('📅', 'مدت', $plan->durationLabel())."\n";
        }
        if ((float) $plan->data_limit_gb > 0) {
            $lines .= Ui::field('📊', 'حجم', Num::persian(Ui::gb((float) $plan->data_limit_gb)).' گیگ')."\n";
        }

        return $lines;
    }

    /**
     * «⚙️ مدت و حجم»: the two settings only some products have, one tap down.
     *
     * They were two buttons on every product's own screen, and a seller of account subscriptions pointed out
     * that for most of what they sell neither applies. Hiding them outright would make them
     * unsettable for the products that need them (a pool of VPN configs), so they sit here instead.
     */
    public function shape(BotContext $context, int $planId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $plan = $this->find($context, $planId);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این محصول پیدا نشد.', show_alert: true);

            return;
        }
        $context->bot->editMessageText(
            text: Ui::screen(
                '⚙️ مدت و حجم · '.Ui::label((string) $plan->name, 40),
                'فقط اگر این محصول مدت یا سقف حجم دارد تنظیم کنید؛ مثلاً کانفیگ آماده. برای اکانت و گیفت‌کارت لازم نیست.',
                '',
                Ui::field('📅', 'مدت', $plan->hasExpiry() ? $plan->durationLabel() : 'ندارد'),
                Ui::field('📊', 'حجم', (float) $plan->data_limit_gb > 0 ? Num::persian(Ui::gb((float) $plan->data_limit_gb)).' گیگ' : 'ندارد'),
            ),
            reply_markup: new InlineKeyboardMarkup()
                ->addRow(
                    new InlineKeyboardButton('📅 مدت', callback_data: "pset:dur:{$plan->id}"),
                    new InlineKeyboardButton('📊 حجم', callback_data: "pset:gb:{$plan->id}"),
                )
                ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "manualp:{$plan->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    // ── one product ──────────────────────────────────────────────────────

    public function detail(BotContext $context, int $planId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }

        $plan = $this->find($context, $planId);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این محصول پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $total = ManualConfig::where('plan_id', $plan->id)->count();
        $sellable = ManualConfig::where('plan_id', $plan->id)->sellable($plan)->count();
        $sold = ManualConfig::where('plan_id', $plan->id)->whereNotNull('sold_at')->count();
        // Stock that is neither sold nor sellable: its own date has passed, or it dies before the
        // product's duration is up. Counted apart because it is the number a seller has to act on —
        // «۱۲ آماده» that is really «۴ آماده و ۸ مرده» is the shape of every «چرا ناموجود شد؟».
        $lapsed = $total - $sold - $sellable;
        $available = $sellable;

        // Two layers: what a seller does with a product every day — fill it, price it, pause it —
        // here, and everything set once behind «⚙️ تنظیمات بیشتر» (more()).
        $keyboard = new InlineKeyboardMarkup()
            ->addRow(
                new InlineKeyboardButton('➕ افزودن مورد', callback_data: "manualadd:{$plan->id}"),
                new InlineKeyboardButton('📥 افزودن گروهی', callback_data: "manualbulk:{$plan->id}"),
            )
            // The pool itself: everything per-item — a title, an expiry, a private note, deleting
            // one — lives behind here.
            ->addRow(
                new InlineKeyboardButton('📋 فهرست انبار', callback_data: "mstock:{$plan->id}:0"),
                new InlineKeyboardButton('📦 فروخته‌شده‌ها', callback_data: "msold:{$plan->id}:0"),
            )
            ->addRow(
                new InlineKeyboardButton('💰 قیمت', callback_data: "pset:price:{$plan->id}"),
                new InlineKeyboardButton($plan->is_active ? '⏸ غیرفعال کردن' : '▶️ فعال کردن', callback_data: "plantoggle:{$plan->id}"),
            )
            ->addRow(new InlineKeyboardButton('⚙️ تنظیمات بیشتر', callback_data: "manualmore:{$plan->id}"))
            ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:manual'));

        $context->bot->editMessageText(
            text: "🛍 محصول: {$plan->name}\n".Ui::RULE."\n"
                // What the customer reads before paying (see invoice text below, PlanLabel::paragraph),
                // so the seller sees the same sentence here.
                .(($about = PlanLabel::description($plan, 200)) !== '' ? "📝 {$about}\n" : '')
                .'💰 قیمت: '.ForeignPrice::line($plan)."\n"
                .self::shapeLine($plan)
                ."📦 موجودی آماده: {$available}\n"
                // The question an empty pool always raises — «why can't anybody buy it?» — answered
                // where the seller is looking.
                .($available === 0
                    ? "⚠️ انبار خالی است؛ مشتری «⛔️ ناموجود» می‌بیند و نمی‌تواند بخرد. موجودی اضافه کنید.\n"
                    : '')
                .($lapsed > 0 ? "⌛️ فروختنی نیست (تاریخ‌گذشته یا کوتاه‌تر از مدت): {$lapsed}\n" : '')
                ."✅ فروخته‌شده: {$sold}\n"
                .'وضعیت: '.($plan->is_active ? '🟢 فعال' : '🔴 غیرفعال')."\n\n"
                .'مدت و حجم همان چیزی است که به مشتری نشان داده می‌شود و انقضای سرویس از آن نوشته می‌شود؛ '
                .'آن را با موردهایی که در انبار می‌ریزید یکی نگه دارید.',
            reply_markup: $keyboard,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * «⚙️ تنظیمات بیشتر» — everything about a product that is set once rather than every day, in
     * groups the screen names: selling, warranty, display, and removal.
     */
    public function more(BotContext $context, int $planId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }

        $plan = $this->find($context, $planId);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این محصول پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $available = ManualConfig::where('plan_id', $plan->id)->sellable($plan)->count();

        $keyboard = new InlineKeyboardMarkup;

        // ── 🛒 فروش ──
        $keyboard->addRow(
            new InlineKeyboardButton('✏️ نام', callback_data: "pset:name:{$plan->id}"),
            // Every answer the create wizard asked for is editable afterwards; with
            // «اپلیکیشن‌ها ← نت‌فلیکس» the category is the edit a seller reaches for.
            new InlineKeyboardButton('📂 دسته: '.Ui::label((string) ($plan->category?->name ?? '—'), 18), callback_data: "mcat:{$plan->id}"),
        );
        $keyboard->addRow(new InlineKeyboardButton(
            PlanLabel::description($plan) !== '' ? '📝 ویرایش توضیح' : '📝 افزودن توضیح',
            callback_data: "pset:desc:{$plan->id}",
        ));
        $keyboard->addRow(
            // A pooled config's expiry and volume, which the create wizard no longer forces; an
            // optional field the few who cap a config pool can still reach.
            new InlineKeyboardButton('⚙️ مدت و حجم', callback_data: "manualshape:{$plan->id}"),
        );
        // The seller's own questions: «برای کدام سرور؟» on a stock item is as real a question as any.
        $questions = PlanField::where('plan_id', $plan->id)->count();
        $keyboard->addRow(new InlineKeyboardButton(
            '📝 فرم سفارش'.($questions > 0 ? ': '.Num::persian((string) $questions).' سؤال' : ''),
            callback_data: "pform:{$plan->id}",
        ));

        // ── 🛡 گارانتی ── a replacement is claimed from the pool. See Support\Replacements.
        $keyboard->addRow(new InlineKeyboardButton(
            '🛡 گارانتی تعویض: '.((int) $plan->warranty_days > 0
                ? Num::persian((string) (int) $plan->warranty_days).' روز'
                : 'ندارد'),
            callback_data: "pset:warranty:{$plan->id}",
        ));

        // ── 🎨 نمایش ──
        $keyboard->addRow(
            new InlineKeyboardButton('🖌 رنگ دکمه', callback_data: "pcolor:{$plan->id}", style: ButtonColor::ofPlan($plan)),
            new InlineKeyboardButton('🗂 بلوک‌های اطلاعات', callback_data: "ibp:{$plan->id}"),
        );

        // ── 🗑 پاک‌کردن ── destructive alone, and never beside «بازگشت»: reaching to leave the screen
        // and deleting the product instead is how «حذف محصول» used to be pressed.
        if ($available > 0) {
            $keyboard->addRow(new InlineKeyboardButton('🧹 خالی‌کردن موردهای فروخته‌نشده', callback_data: "manualclear:{$plan->id}"));
        }
        $keyboard->addRow(new InlineKeyboardButton('🗑 حذف محصول', callback_data: "manualdelask:{$plan->id}", style: Ui::DESTRUCTIVE))
            ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "manualp:{$plan->id}"));

        $context->bot->editMessageText(
            text: Ui::screen(
                '⚙️ تنظیمات «'.Ui::label((string) $plan->name, 30).'»',
                'چیزهایی که یک بار تنظیم می‌شوند:',
                '🛒 فروش — نام، دسته، توضیح، مدت و حجم، فرم سفارش',
                '🛡 گارانتی تعویض',
                '🎨 نمایش — رنگ دکمه، بلوک‌های اطلاعات',
                '🗑 پاک‌کردن',
            ),
            reply_markup: $keyboard,
        );
        $context->bot->answerCallbackQuery();
    }

    // ── stocking the pool ────────────────────────────────────────────────

    public function addConfigStart(BotContext $context, int $planId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }

        $admin = $context->user();
        $this->wizard->arm($admin, "manualcfg:{$planId}");
        $context->bot->editMessageText(
            text: "➕ یک مورد را بفرستید.\n"
                .'هرچه مشتری باید بگیرد: نام کاربری و رمز، کد، لینک، یا یک کانفیگ vless/vmess.',
            reply_markup: $this->stepKeyboard($admin),
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * Stocking many at once — by message, or by file.
     *
     * A pasted message is capped by Telegram at 4096 characters, which is about a dozen configs. A
     * seller loading a hundred was doing it in eight goes, and the eighth one was where the duplicate
     * crept in. A `.txt` has no such ceiling, and it is also the shape the thing already lives in:
     * whatever tool produced the configs wrote them to a file.
     */
    public function bulkStart(BotContext $context, int $planId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }

        $admin = $context->user();
        $this->wizard->arm($admin, "manualbulk:{$planId}");
        $context->bot->editMessageText(
            text: Ui::screen('📥 افزودن گروهی',
                'هر مورد در یک خط جداگانه.',
                '',
                '• می‌توانید همه را در یک پیام بفرستید،',
                '• یا یک فایل `.txt` آپلود کنید — برای تعداد زیاد این راه بهتر است، چون پیام تلگرام سقف طول دارد و فایل ندارد.',
            ),
            reply_markup: $this->stepKeyboard($admin),
        );
        $context->bot->answerCallbackQuery();
    }

    /** Telegram hands a bot files up to 20 MB; a config list is a few kilobytes of it. */
    private const BULK_MAX_BYTES = 2 * 1024 * 1024;

    /**
     * Every document this screen can be handed, from the shared `onDocument` entry point.
     *
     * Two steps accept a file — the bulk loader and an item's «📎 فایل» — and both are recognised by
     * the armed state, never assumed: every document the bot receives passes through here, and only
     * a seller standing on one of those two steps meant it for the pool. Anything else falls through
     * to the next consumer (the migration importer).
     */
    public function receiveDocument(BotContext $context): bool
    {
        return $this->receiveBulkFile($context) || $this->receiveItemFile($context);
    }

    /**
     * A `.txt` dropped onto the bulk step.
     */
    public function receiveBulkFile(BotContext $context): bool
    {
        $admin = $context->user();
        $awaiting = (string) ($admin->meta['awaiting'] ?? '');
        if (! str_starts_with($awaiting, 'manualbulk:')) {
            return false;
        }
        if (! $this->guards->hasScope($context->tenant, $context->telegramId(), 'catalog')) {
            return false;
        }

        $planId = (int) substr($awaiting, strlen('manualbulk:'));
        $document = $context->bot->message()?->document;
        if ($document === null) {
            return false;
        }

        // Text only. The loader splits the file's BYTES into lines, so a .zip or a screenshot dropped
        // here by mistake would have become a pool of binary garbage sold as configs.
        $mime = strtolower((string) ($document->mime_type ?? ''));
        $name = strtolower((string) ($document->file_name ?? ''));
        $isText = str_starts_with($mime, 'text/')
            || in_array($mime, ['application/json', 'application/octet-stream'], true) && preg_match('/\.(txt|csv|conf|list)$/', $name) === 1
            || preg_match('/\.(txt|csv|conf|list)$/', $name) === 1;
        if (! $isText) {
            $context->bot->sendMessage(
                text: '❌ این فایل متنی نیست. یک فایل .txt بفرستید که هر خطش یک مورد باشد.',
                reply_markup: $this->stepKeyboard($admin),
            );

            return true;
        }

        if ((int) ($document->file_size ?? 0) > self::BULK_MAX_BYTES) {
            $context->bot->sendMessage(
                text: '❌ فایل بزرگ‌تر از ۲ مگابایت است. فهرست را در چند فایل کوچک‌تر بفرستید.',
                reply_markup: $this->stepKeyboard($admin),
            );

            return true;
        }

        try {
            $file = $context->bot->getFile((string) $document->file_id);
            $path = storage_path('app/manual-bulk-'.$context->tenant->id.'-'.bin2hex(random_bytes(6)).'.txt');
            if ($file === null || $file->save($path) !== true) {
                throw new \RuntimeException('download failed');
            }
            $blob = (string) file_get_contents($path);
            @unlink($path);
        } catch (Throwable $e) {
            report($e);
            $context->bot->sendMessage(
                text: '❌ خواندن فایل ناموفق بود. دوباره تلاش کنید یا موردها را در پیام بفرستید.',
                reply_markup: $this->stepKeyboard($admin),
            );

            return true;
        }

        $this->saveBulk($context, $admin, $planId, $blob);

        return true;
    }

    public function saveConfig(BotContext $context, BotUser $admin, int $planId, string $config): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $plan = $this->find($context, $planId);
        if (! $plan) {
            $context->bot->sendMessage(text: 'محصول یافت نشد.', reply_markup: $this->backTo('admin:manual'));

            return;
        }

        $config = trim($config);
        if ($config === '') {
            $this->wizard->arm($admin, "manualcfg:{$planId}");
            $context->bot->sendMessage(
                text: 'مورد خالی است. دوباره بفرستید:',
                reply_markup: $this->stepKeyboard($admin),
            );

            return;
        }
        // The rule the bulk loader and the item editor already apply: one credential, one row — a
        // line stocked twice is the same account sold to two customers.
        if (ManualConfig::where('plan_id', $plan->id)->where('config', $config)->exists()) {
            $this->wizard->arm($admin, "manualcfg:{$planId}");
            $context->bot->sendMessage(
                text: '❌ این مورد همین حالا در انبار این محصول هست. مورد دیگری بفرستید:',
                reply_markup: $this->stepKeyboard($admin),
            );

            return;
        }

        ManualConfig::create(['tenant_id' => $context->tenant->id, 'plan_id' => $plan->id, 'config' => $config]);

        $context->bot->sendMessage(
            text: '✅ مورد اضافه شد.',
            reply_markup: new InlineKeyboardMarkup()->addRow(
                new InlineKeyboardButton('📋 مدیریت محصول', callback_data: "manualp:{$plan->id}"),
            ),
        );
    }

    public function saveBulk(BotContext $context, BotUser $admin, int $planId, string $blob): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $plan = $this->find($context, $planId);
        if (! $plan) {
            $context->bot->sendMessage(text: 'محصول یافت نشد.', reply_markup: $this->backTo('admin:manual'));

            return;
        }

        // Each config on its own line (a config payload never spans lines).
        $lines = array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $blob)), fn ($line) => $line !== '');

        // Lines this pool already holds are skipped rather than stocked twice. A seller loading a
        // hundred configs in several goes — which is what the message-length cap forced, and what a
        // re-uploaded file does — would otherwise sell the same credential to two customers, and the
        // second one finds out when their service stops working.
        $existing = ManualConfig::where('plan_id', $plan->id)->pluck('config')->all();
        $seen = array_flip($existing);
        $added = 0;
        $skipped = 0;
        foreach ($lines as $line) {
            if (isset($seen[$line])) {
                $skipped++;

                continue;
            }
            $seen[$line] = true;
            ManualConfig::create(['tenant_id' => $context->tenant->id, 'plan_id' => $plan->id, 'config' => $line]);
            $added++;
        }

        $context->bot->sendMessage(
            text: '✅ '.$added.' مورد اضافه شد.'
                .($skipped > 0 ? "\n♻️ {$skipped} مورد تکراری بود و اضافه نشد." : ''),
            reply_markup: new InlineKeyboardMarkup()->addRow(
                new InlineKeyboardButton('📋 مدیریت محصول', callback_data: "manualp:{$plan->id}"),
            ),
        );
    }

    // ── the pool, as rows rather than a number ──────────────────────────

    /**
     * Every item in this product's pool, a page at a time.
     *
     * The screen this feature never had. A seller could read «۴۰ کانفیگ آماده» and could not see one
     * of them: not to check what they had stocked, not to find the one a customer is asking about,
     * not to remove a single bad line without emptying the whole pool («🧹 خالی‌کردن» was the only
     * delete, and it takes everything).
     */
    public function stock(BotContext $context, int $planId, int $page = 0): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $plan = $this->find($context, $planId);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این محصول پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $query = ManualConfig::where('plan_id', $plan->id)->whereNull('sold_at');
        $total = (clone $query)->count();
        $page = Pager::clamp($page, $total);
        $items = $query->orderBy('id')->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        $kb = new InlineKeyboardMarkup;
        foreach ($items as $item) {
            // The mark says whether this row can still be sold, which is the only question a stock
            // list has to answer at a glance: ⌛️ its date has passed, ⏳ it dies before the product's
            // duration is up, 🟢 it will be sold.
            $why = $item->unsellableReason($plan);
            $mark = $why === null ? '🟢' : (string) strtok($why, ' ');
            $kb->addRow(new InlineKeyboardButton(
                $mark.' '.Ui::label($item->label(), 30)
                    .($item->file_id ? ' 📎' : '')
                    .($item->expires_on ? ' · '.Jalali::date($item->expires_on) : ''),
                callback_data: "mitem:{$item->id}",
            ));
        }
        Pager::addNav($kb, $total, $page, fn (int $p) => "mstock:{$plan->id}:{$p}");
        $kb->addRow(
            new InlineKeyboardButton('➕ افزودن', callback_data: "manualadd:{$plan->id}"),
            new InlineKeyboardButton('📥 گروهی', callback_data: "manualbulk:{$plan->id}"),
        );
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "manualp:{$plan->id}"));

        $lines = [Ui::field('🧾', 'محصول', Ui::label((string) $plan->name, 40))];
        $lines[] = $items->isEmpty()
            ? 'انبار این محصول خالی است. با «➕ افزودن» مورد بریزید.'
            : 'روی هر مورد بزنید تا عنوان، تاریخ انقضا و یادداشتش را ببینید یا حذفش کنید.';
        if (($nav = Pager::label($total, $page)) !== '' && $total > Pager::PER_PAGE) {
            $lines[] = '';
            $lines[] = "📄 {$nav}";
        }

        $context->bot->editMessageText(text: Ui::screen('📋 فهرست انبار', ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * One item — the payload, and the three things a seller keeps beside it.
     *
     * The payload is shown whole and copyable: a seller checking stock is usually checking THIS, and
     * a truncated config is one they have to go and find somewhere else.
     */
    public function item(BotContext $context, int $itemId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $item = $this->stockItem($context, $itemId);
        if (! $item) {
            $context->bot->answerCallbackQuery(text: 'این مورد پیدا نشد؛ ممکن است حذف یا فروخته شده باشد.', show_alert: true);

            return;
        }

        $lines = [
            Ui::field('🏷', 'عنوان', e($item->label())),
            Ui::field('📅', 'انقضای این مورد', $item->expires_on
                ? Jalali::date($item->expires_on)
                : 'از مدت محصول حساب می‌شود'),
        ];
        // Said on the card, not only implied by a mark on the list: «why is this one not selling»
        // is the question the seller opened this screen with.
        if (($why = $item->unsellableReason($item->plan)) !== null) {
            $lines[] = '⛔️ فروخته نمی‌شود — '.$why.'. تاریخش را درست کنید یا حذفش کنید.';
        }
        if (trim((string) $item->note) !== '') {
            $lines[] = Ui::field('📝', 'یادداشت شما', e(Ui::label((string) $item->note, 120)));
        }
        if ($item->file_name) {
            $lines[] = Ui::field('📎', 'فایل پیوست', e((string) $item->file_name));
        }
        $lines[] = '';
        $lines[] = '<code>'.htmlspecialchars(Ui::clip((string) $item->config, 600), ENT_QUOTES).'</code>';

        $kb = new InlineKeyboardMarkup;
        CopyButton::addTo($kb, CopyButton::for('📋 کپی متن', (string) $item->config));
        $kb->addRow(
            new InlineKeyboardButton('🏷 عنوان', callback_data: "mset:title:{$item->id}"),
            new InlineKeyboardButton('📅 انقضا', callback_data: "mset:exp:{$item->id}"),
            new InlineKeyboardButton('📝 یادداشت', callback_data: "mset:note:{$item->id}"),
        );
        // The payload and the file are the item; the three above are notes beside it. Editable for
        // the same reason the rest is: a typo in a pasted config is otherwise «delete, re-add, lose
        // the title and the date».
        $kb->addRow(
            new InlineKeyboardButton('✏️ متن', callback_data: "mset:cfg:{$item->id}"),
            new InlineKeyboardButton($item->file_id ? '📎 تغییر فایل' : '📎 فایل پیوست', callback_data: "mset:file:{$item->id}"),
        );
        $kb->addRow(new InlineKeyboardButton('🗑 حذف این مورد', callback_data: "mitemdelask:{$item->id}", style: Ui::DESTRUCTIVE));
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "mstock:{$item->plan_id}:0"));

        $context->bot->editMessageText(text: Ui::screen('📦 مورد انبار', ...$lines), reply_markup: $kb, parse_mode: 'HTML');
        $context->bot->answerCallbackQuery();
    }

    /** One field at a time, each cancelable — never «عنوان | تاریخ | یادداشت» in one message. */
    public function askItemField(BotContext $context, string $field, int $itemId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        if (! in_array($field, self::ITEM_FIELDS, true)) {
            $context->bot->answerCallbackQuery();

            return;
        }
        $item = $this->stockItem($context, $itemId);
        if (! $item) {
            $context->bot->answerCallbackQuery(text: 'این مورد پیدا نشد؛ ممکن است حذف یا فروخته شده باشد.', show_alert: true);

            return;
        }

        $admin = $context->user();
        $this->wizard->arm($admin, "mitemset:{$field}:{$itemId}");
        $context->bot->editMessageText(
            text: match ($field) {
                'title' => "🏷 عنوان این مورد\n━━━━━━━━━━━━━━\nیک نام کوتاه بفرستید تا در فهرست انبار به‌جای متن خودش دیده شود.\nبرای پاک‌کردن «-» بفرستید:",
                'exp' => "📅 انقضای این مورد\n━━━━━━━━━━━━━━\nتاریخی که خودِ این مورد می‌میرد — شمسی یا میلادی:\n۱۴۰۵/۰۹/۲۰  یا  2026-12-11\n\nبرای اینکه از مدت محصول حساب شود «-» بفرستید:",
                'cfg' => "✏️ متن این مورد\n━━━━━━━━━━━━━━\nمتن تازه را بفرستید؛ جای متن فعلی را می‌گیرد. عنوان، تاریخ و یادداشت دست‌نخورده می‌مانند:",
                'file' => "📎 فایل پیوست\n━━━━━━━━━━━━━━\nفایلی که همراه این مورد به مشتری داده می‌شود (.ovpn، .conf، فایل اکانت…) را همین‌جا آپلود کنید.\nهنگام فروش، ارسال دوباره و تعویض، همراه متن فرستاده می‌شود.\n\nبرای برداشتن فایل فعلی «-» بفرستید:",
                default => "📝 یادداشت\n━━━━━━━━━━━━━━\nبرای خودتان بنویسید؛ به مشتری نشان داده نمی‌شود.\nبرای پاک‌کردن «-» بفرستید:",
            },
            reply_markup: $this->stepKeyboard($admin),
        );
        $context->bot->answerCallbackQuery();
    }

    public function saveItemField(BotContext $context, BotUser $admin, string $payload, string $value): void
    {
        if (! $this->guards->hasScope($context->tenant, (int) $admin->telegram_id, 'catalog')) {
            return;
        }

        [$field, $id] = array_pad(explode(':', $payload, 2), 2, '');
        $item = $this->stockItem($context, (int) $id);
        if (! $item || ! in_array($field, self::ITEM_FIELDS, true)) {
            $context->bot->sendMessage(text: 'این مورد پیدا نشد.', reply_markup: $this->backTo('admin:manual'));

            return;
        }

        $value = trim($value);
        $clear = $value === '-';
        $note = '';

        if ($field === 'file') {
            // The file itself arrives as a document (receiveItemFile); text on this step can only
            // mean «take the file off».
            if (! $clear) {
                $this->reask($context, $admin, "mitemset:file:{$item->id}", '❌ متن فرستادید. فایل را آپلود کنید، یا برای برداشتن فایل فعلی «-» بفرستید:');

                return;
            }
            $item->update(['file_id' => null, 'file_name' => null]);
        } elseif ($field === 'cfg') {
            if ($clear || $value === '') {
                $this->reask($context, $admin, "mitemset:cfg:{$item->id}", '❌ متن خالی نمی‌شود. متن تازه را بفرستید:');

                return;
            }
            // The same rule the bulk loader applies: one credential, one row. Editing an item into a
            // copy of another would sell the same thing to two customers.
            $duplicate = ManualConfig::where('plan_id', $item->plan_id)->whereKeyNot($item->id)->where('config', $value)->exists();
            if ($duplicate) {
                $this->reask($context, $admin, "mitemset:cfg:{$item->id}", '❌ این مورد همین حالا در انبار این محصول هست. متن دیگری بفرستید:');

                return;
            }
            $item->update(['config' => $value]);
        } elseif ($field === 'exp' && ! $clear) {
            // A DAY, not an instant — When::parseDate, which round-trips and so refuses a date that
            // does not exist rather than letting Carbon roll «۱۴۰۵/۱۲/۳۲» quietly into the next month.
            // (When::parse() wants a time of day as well, and was refusing the prompt's own example.)
            $date = When::parseDate($value);
            if (! $date) {
                $this->reask($context, $admin, "mitemset:exp:{$item->id}", "❌ تاریخ نامعتبر است. این‌گونه بفرستید:\n۱۴۰۵/۰۹/۲۰  یا  2026-12-11");

                return;
            }
            $item->update(['expires_on' => $date->toDateString()]);

            // Told now, while the seller is looking at the date, rather than discovered later as a
            // product that reads «ناموجود» with stock in it.
            if (($why = $item->fresh()->unsellableReason($item->plan)) !== null) {
                $note = "\n⚠️ با این تاریخ، این مورد فروخته نمی‌شود — {$why}.";
            }
        } else {
            $item->update(match ($field) {
                'title' => ['title' => $clear ? null : Ui::label($value, 40)],
                'note' => ['note' => $clear ? null : mb_substr($value, 0, 300)],
                default => ['expires_on' => null],
            });
        }

        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => null])]);
        $context->bot->sendMessage(
            text: '✅ ثبت شد.'.$note,
            reply_markup: new InlineKeyboardMarkup()
                ->addRow(new InlineKeyboardButton('📦 مشاهده مورد', callback_data: "mitem:{$item->id}")),
        );
    }

    /** The per-item fields a seller may set, and the only values `mset:` / `mitemset:` accept. */
    private const ITEM_FIELDS = ['title', 'exp', 'note', 'cfg', 'file'];

    /**
     * A document dropped onto an item's «📎 فایل» step.
     *
     * Kept by file_id only: Telegram keeps the bytes, and the bot re-sends them by reference at sale,
     * on «ارسال دوباره» and on a replacement — nothing is downloaded and nothing sits on disk.
     */
    public function receiveItemFile(BotContext $context): bool
    {
        $admin = $context->user();
        $awaiting = (string) ($admin->meta['awaiting'] ?? '');
        if (! str_starts_with($awaiting, 'mitemset:file:')) {
            return false;
        }
        if (! $this->guards->hasScope($context->tenant, $context->telegramId(), 'catalog')) {
            return false;
        }

        $document = $context->bot->message()?->document;
        if ($document === null) {
            return false;
        }

        $item = $this->stockItem($context, (int) substr($awaiting, strlen('mitemset:file:')));
        if (! $item) {
            $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => null])]);
            $context->bot->sendMessage(text: 'این مورد پیدا نشد.', reply_markup: $this->backTo('admin:manual'));

            return true;
        }

        $item->update([
            'file_id' => (string) $document->file_id,
            'file_name' => Ui::clip((string) ($document->file_name ?: 'file'), 120),
        ]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => null])]);

        $context->bot->sendMessage(
            text: '✅ فایل «'.e((string) $item->file_name).'» به این مورد پیوست شد؛ همراه متنش برای خریدار فرستاده می‌شود.',
            reply_markup: new InlineKeyboardMarkup()
                ->addRow(new InlineKeyboardButton('📦 مشاهده مورد', callback_data: "mitem:{$item->id}")),
        );

        return true;
    }

    public function confirmItemDelete(BotContext $context, int $itemId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $item = $this->stockItem($context, $itemId);
        if (! $item) {
            $context->bot->answerCallbackQuery(text: 'این مورد پیدا نشد؛ ممکن است حذف یا فروخته شده باشد.', show_alert: true);

            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen('🗑 حذف از انبار',
                Ui::field('🏷', 'مورد', e($item->label())),
                '',
                'این مورد از انبار حذف می‌شود و دیگر فروخته نمی‌شود. مطمئنید؟',
            ),
            reply_markup: new InlineKeyboardMarkup()
                ->addRow(
                    new InlineKeyboardButton('✅ بله، حذف کن', callback_data: "mitemdel:{$item->id}", style: Ui::DESTRUCTIVE),
                    new InlineKeyboardButton('❌ انصراف', callback_data: "mitem:{$item->id}"),
                ),
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function deleteItem(BotContext $context, int $itemId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $item = $this->stockItem($context, $itemId);
        if (! $item) {
            $context->bot->answerCallbackQuery(text: 'این مورد پیدا نشد؛ ممکن است حذف یا فروخته شده باشد.', show_alert: true);

            return;
        }

        $planId = (int) $item->plan_id;
        $item->delete();

        $context->bot->answerCallbackQuery(text: 'حذف شد ✅');
        $this->stock($context, $planId);
    }

    // ── what has already gone out ───────────────────────────────────────

    /**
     * «📦 فروخته‌شده‌ها» — which item went to whom, and the way to send it again.
     *
     * Both halves are things WizWiz advertises on its own feature list («نمایش حساب‌های فروخته‌شده هر
     * طرح», «دریافت پیکربندی‌های فروخته‌شده») and this bot had neither: the product screen showed a
     * count of sales and no way to see one. So «کانفیگی که خریدم پاک شد» — a customer clearing their
     * chat, which happens weekly — had no answer except reissuing the service by hand.
     */
    public function sold(BotContext $context, int $planId, int $page = 0): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $plan = $this->find($context, $planId);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این محصول پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $query = ManualConfig::where('plan_id', $plan->id)->whereNotNull('sold_at');
        $total = (clone $query)->count();
        $page = Pager::clamp($page, $total);
        $items = $query->with(self::soldTo())->latest('sold_at')
            ->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        $kb = new InlineKeyboardMarkup;
        $lines = [Ui::field('🧾', 'محصول', Ui::label((string) $plan->name, 40)), ''];

        if ($items->isEmpty()) {
            $lines[] = 'هنوز از این محصول چیزی فروخته نشده است.';
        } else {
            foreach ($items as $item) {
                $buyer = $item->order?->botUser;
                $who = trim((string) ($buyer?->first_name ?? '')) ?: (string) ($buyer?->telegram_id ?? '—');
                // An item a replacement retired is history, not a service: its buyer holds a different
                // credential now, and re-sending this one would hand them the dead config back.
                if ($item->wasReplaced()) {
                    $lines[] = '⛔️ '.$item->label().' → '.$who.' · تعویض شد '.Jalali::date($item->replaced_at);

                    continue;
                }
                $kb->addRow(new InlineKeyboardButton(
                    '📤 '.Ui::label($item->label(), 22).' — '.Ui::label($who, 14),
                    callback_data: "msoldsend:{$item->id}",
                ));
                $lines[] = '• '.$item->label().' → '.$who.' · '.Jalali::date($item->sold_at);
            }
            $lines[] = '';
            $lines[] = 'روی هر مورد بزنید تا همان متن دوباره برای خریدارش فرستاده شود. ⛔️ = با تعویض کنار گذاشته شده.';
        }

        Pager::addNav($kb, $total, $page, fn (int $p) => "msold:{$plan->id}:{$p}");
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "manualp:{$plan->id}"));

        if (($nav = Pager::label($total, $page)) !== '' && $total > Pager::PER_PAGE) {
            $lines[] = '';
            $lines[] = "📄 {$nav}";
        }

        $context->bot->editMessageText(text: Ui::screen('📦 فروخته‌شده‌ها', ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * Send a sold item to its buyer again.
     *
     * To the BUYER, never to the admin who tapped it and never to an id from the callback: the
     * recipient is read from the order the item was sold on, so this can only ever re-deliver
     * something to the person who already paid for it.
     */
    public function resend(BotContext $context, int $itemId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }

        $item = ManualConfig::where('tenant_id', $context->tenant->id)
            ->whereNotNull('sold_at')->with(self::soldTo())->find($itemId);

        if (! $item) {
            $context->bot->answerCallbackQuery(text: 'این مورد پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        if ($item->wasReplaced()) {
            $context->bot->answerCallbackQuery(text: 'این مورد با تعویض کنار گذاشته شده و دیگر کار نمی‌کند. مورد جایگزینش را بفرستید.', show_alert: true);

            return;
        }

        $buyer = $item->order?->botUser;
        if (! $buyer?->telegram_id) {
            $context->bot->answerCallbackQuery(text: 'خریدار این مورد در دسترس نیست.', show_alert: true);

            return;
        }

        // Through the buyer's OWN shop. A pool item of this shop sold in one of its resellers'
        // sub-bots went to a customer of that sub-bot, who has never opened this bot: a message from
        // here would not be delivered, and would carry the wrong shop's name if it were.
        $via = (int) $buyer->tenant_id === (int) $context->tenant->id
            ? $context->bot
            : (($shop = Tenant::find($buyer->tenant_id)) ? TelegramSender::bot($shop) : null);
        if ($via === null) {
            $context->bot->answerCallbackQuery(text: 'خریدار این مورد در دسترس نیست.', show_alert: true);

            return;
        }

        $failure = CustomerNotice::deliver(
            $via,
            $buyer,
            Ui::screen('📦 ارسال دوبارهٔ سرویس شما',
                Ui::field('🧾', 'محصول', Ui::label((string) $item->plan?->name, 40)),
                '',
                $item->config,
            ),
            new InlineKeyboardMarkup()->addRow(
                new InlineKeyboardButton('📦 سرویس‌های من', callback_data: 'menu:services'),
            ),
        );

        // The attached file goes with it, the way it did at the sale — a re-send that brought back
        // the text and not the .ovpn would be half of what they bought.
        if ($failure === null && $item->file_id) {
            try {
                $via->sendDocument(document: (string) $item->file_id, chat_id: (int) $buyer->telegram_id, caption: '📎 '.($item->file_name ?: 'فایل سرویس'));
            } catch (Throwable $e) {
                report($e);
            }
        }

        AuditLog::record($context->tenant->id, 'manual_config.resent', (int) $context->bot->userId(), $item, [
            'to' => (int) $buyer->telegram_id,
        ]);

        $context->bot->answerCallbackQuery(
            text: $failure === null ? 'دوباره فرستاده شد ✅' : 'ارسال نشد: '.$failure,
            show_alert: $failure !== null,
        );
    }

    /**
     * The order a sold item went out on, and its buyer — loaded across the tenant scope.
     *
     * The item is this shop's stock, but a pool product is sold in its resellers' sub-bots too, and
     * there the order and the customer are the RESELLER's rows. Scoped, inside this shop's webhook,
     * they loaded as null: the sold list named nobody and the re-send said the buyer was gone. The
     * rows are reached only through this shop's own item, so nothing wider is exposed.
     *
     * @return array<string, \Closure>
     */
    private static function soldTo(): array
    {
        return ['order' => fn ($q) => $q->withoutGlobalScope(TenantScope::class)
            ->with(['botUser' => fn ($q) => $q->withoutGlobalScope(TenantScope::class)])];
    }

    /**
     * An UNSOLD item of this shop.
     *
     * Sold rows are deliberately unreachable from here: that row IS a customer's service — the record
     * of which credential they hold — so editing or deleting it would rewrite somebody's purchase.
     * The sold list reads them; nothing in this screen writes them.
     */
    private function stockItem(BotContext $context, int $itemId): ?ManualConfig
    {
        return ManualConfig::where('tenant_id', $context->tenant->id)
            ->whereNull('sold_at')
            ->find($itemId);
    }

    public function clearUnsold(BotContext $context, int $planId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }

        // Only unsold rows. A sold config's row IS the customer's service — the record of which
        // credential they hold — so emptying stock must never touch it.
        if ($plan = $this->find($context, $planId)) {
            ManualConfig::where('plan_id', $plan->id)->whereNull('sold_at')->delete();
        }

        $context->bot->answerCallbackQuery(text: 'موردهای فروخته‌نشده حذف شدند.');
        $this->more($context, $planId);
    }

    // ── removing a product ───────────────────────────────────────────────

    public function confirmDelete(BotContext $context, int $planId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }

        $context->bot->editMessageText(
            text: "🗑 حذف این محصول و موردهای فروخته‌نشدهٔ آن؟\n\nموردهایی که فروخته شده‌اند پاک نمی‌شوند؛ سرویسِ خریدارانشان است و همراه سفارششان می‌ماند.",
            reply_markup: new InlineKeyboardMarkup()->addRow(
                // «✅ بله، حذف کن», not «🗑 …» — the house convention keeps 🗑 for the button that OPENS
                // a confirmation, which is what lets BotUiIntegrityTest tell a one-tap delete from a
                // confirmed one by the label alone.
                new InlineKeyboardButton('✅ بله، حذف کن', callback_data: "manualdel:{$planId}"),
                new InlineKeyboardButton('❌ انصراف', callback_data: "manualp:{$planId}"),
            ),
        );
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, int $planId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        // Its unsold stock goes with it; the items already sold stay as the buyers' purchases, and the
        // delete is recorded with both counts and who did it (Plan's `deleting` hook).
        if ($plan = $this->find($context, $planId)) {
            Plan::deletingAs($context->telegramId(), fn () => $plan->delete());
        }

        $context->bot->answerCallbackQuery(text: 'حذف شد.');
        $this->index($context);
    }

    public const NOT_SELLABLE = 'این محصول در حال حاضر قابل سفارش نیست.';

    public const SOLD_OUT = 'موجودی این محصول تمام شده است.';

    /**
     * Why this product may not be sold to this shop's customers right now, or null when it may.
     *
     * One definition for every door that sells a ready product — the bot's buy tap and the mini app's
     * order endpoint — because the answer is asked on the ACTION and a second spelling of it is how
     * one door comes to sell what the other has closed. Not about the buyer: who may see a product at
     * all is BuyScreen::findProduct()'s question.
     */
    public function saleRefusal(Tenant $tenant, Plan $plan): ?string
    {
        if (ResellerCatalog::isHidden($tenant, (int) $plan->id)) {
            return self::NOT_SELLABLE;
        }

        // `PlanStock::soldOut()`, not a raw count of unsold rows. The two disagreed about stock whose
        // own expiry had passed: the product list drew «⛔️ ناموجود»,
        // while this — reached directly by a `plan:{id}` from an older message — took the money and
        // let `claimManualConfig` refuse to hand anything over. It also answers correctly for a
        // product nobody stocks a shelf for, which has no pool to count.
        if (PlanStock::soldOut($plan)) {
            return self::SOLD_OUT;
        }

        return null;
    }

    /**
     * The pending order for a fixed-price ready product — priced, stamped, its offer spent.
     *
     * Everything buy() did between «the cap is not reached» and «draw the invoice», lifted out so the
     * mini app mints the same order with the same meta keys. The bot's own form state is only cleared
     * when the bot's wizard produced these answers: an app order never touched it, and wiping it
     * would cancel a form the same customer has half-filled in the chat.
     *
     * @param  list<array{key:string, label:string, type:string, value:string, file_name?:string}>  $answers
     */
    public function mintFixedOrder(Tenant $tenant, BotUser $user, Plan $plan, array $answers, bool $consumesWizardForm = false): Order
    {
        // …and WHY it is that price. A group rate was being applied here and named nowhere, so a
        // shop's VIP paid 15٪ less on a ready product with nothing on the invoice, in the sale
        // notification or in the monthly discount report to say so — the one thing
        // `Support\PriceBreakdown` exists to prevent, on the one shelf that never stamped it.
        $quote = app(PricingService::class)->quote($plan, null, $user->activeReseller(), $user);
        $price = (int) $quote['amount'];
        $order = Order::create([
            'tenant_id' => $tenant->id,
            'bot_user_id' => $user->id,
            'plan_id' => $plan->id,
            'reseller_id' => $user->activeReseller()?->id,
            'type' => 'new',
            'status' => 'pending',
            'amount' => $price,
            'currency' => $tenant->currency ?? 'IRT',
            'meta' => array_filter([
                'manual' => true,
                'quote' => $quote['source'] === null ? null : $quote,
                // The seller's questions and this customer's answers, copied onto the sale. Read
                // back by the queue card and never through `plan_fields`, so a form edited tomorrow
                // cannot restate what somebody was asked today.
                'answers' => $answers === [] ? null : $answers,
            ]),
        ]);
        if ($consumesWizardForm) {
            app(ServiceFormScreen::class)->clear($user);
        }

        // A ready product is a purchase like any other, so a code the customer is carrying — a
        // campaign offer, or the welcome code they were given on a referral link — is spent here
        // too. Before the message is drawn, because the amount is in it.
        app(DiscountEntryScreen::class)->spendPendingOffer($tenant, $user, $order);

        return $order->fresh() ?? $order;
    }

    /**
     * A manual plan is bought directly — there is no location step, because a pooled
     * config lives on no node.
     *
     * This stayed in the trait when the rest of manual sales migrated, for one reason: it ends at the
     * payment keyboard, and that was a `protected static` on the handler layer. Now that
     * PaymentKeyboard is its own thing, the last piece of this domain can come across too.
     */
    public function buy(BotContext $context, Plan $plan): void
    {
        $user = $context->user();

        // Asked on the ACTION: see saleRefusal().
        if (($refusal = $this->saleRefusal($context->tenant, $plan)) !== null) {
            $context->bot->answerCallbackQuery(text: $refusal, show_alert: true);

            return;
        }

        // The seller's own questions come first — before the quantity, before the recipient, before
        // any money. A product with no form answers false and nothing below changes. When the last
        // answer arrives the form re-enters THIS method, which is why the check is «is it already
        // answered» rather than «does it have fields».
        if (app(ServiceFormScreen::class)->start($context, $plan)) {
            return;
        }

        $order = $this->mintFixedOrder($context->tenant, $user, $plan, app(ServiceFormScreen::class)->answersFor($user, $plan), consumesWizardForm: true);
        $price = (int) $order->amount;

        // Named on the invoice the customer is looking at, not only on the one the seller reads
        // later: this message carries the payment buttons, so it IS the invoice for this shelf.
        // Plain text, not HTML: this message is sent without a parse mode (the plan's own name is
        // interpolated into it raw), so a struck-through list price would arrive as literal «<s>».
        $why = PriceBreakdown::lines($order, html: false);
        $why = $why === [] ? '' : implode("\n", $why)."\n";

        // Their own answers, shown back before they pay — the last moment a mistyped player id or
        // email costs nothing to fix.
        $said = FormAnswers::lines($order->meta['answers'] ?? null);
        $said = $said === [] ? '' : "\n".implode("\n", $said);

        // What the seller wrote about this product, on the last screen before the money.
        //
        // The admin card labels that field «روی پیش‌فاکتور» and this shelf never put it on one, so
        // the promise was only kept for panel plans (InvoiceView). On a ready config, the
        // description IS the specification — what the code covers, which region, how long — and
        // without it the customer is deciding on a name and a number. Raw, not escaped: this message
        // is sent with no parse mode, so an entity here would arrive as literal «&amp;».
        $about = PlanLabel::paragraph($plan);
        $about = $about === '' ? '' : "\n📝 {$about}\n";
        // Its info blocks too — plain, like the rest of this message. See InfoBlocks.
        $info = InfoBlocks::plain($plan);
        $about .= $info === '' ? '' : "\n{$info}\n";

        $keyboard = PaymentKeyboard::forOrder($context->tenant, $order->id, app(BuyScreen::class)->productShelfBack($context, $plan));

        $context->bot->editMessageText(
            text: "🧾 {$plan->name}\n{$about}{$why}💰 مبلغ: ".number_format($price)." تومان{$said}\n\nروش پرداخت را انتخاب کنید:",
            // Back to the manual-products list (its real parent), not the orphaned old category chain.
            reply_markup: $keyboard,
        );
        $context->bot->answerCallbackQuery();
    }

    /** «📂 دسته» — where else this product could sit. */
    public function askCategory(BotContext $context, int $planId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }

        $plan = $this->find($context, $planId);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این محصول پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $categories = $context->tenant->categories()->orderBy('sort_order')->orderBy('id')->take(60)->get();
        $keyboard = new InlineKeyboardMarkup;

        foreach (CategoryTree::rows($categories) as [$category, $nested]) {
            if ((int) $category->id === (int) $plan->category_id) {
                continue;   // it is already here
            }
            $keyboard->addRow(new InlineKeyboardButton(
                CategoryTree::label($category, $nested),
                callback_data: "mcatset:{$plan->id}:{$category->id}",
            ));
        }
        $keyboard->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "manualp:{$plan->id}"));

        $context->bot->editMessageText(
            text: Ui::screen('📂 دستهٔ سرویس آماده',
                Ui::field('🧾', 'محصول', Ui::label((string) $plan->name, 30)),
                Ui::field('📂', 'الان', Ui::label((string) ($plan->category?->name ?? '—'), 24)),
                '',
                'دستهٔ تازه را انتخاب کنید. مشتری بلافاصله محصول را زیر همان می‌بیند.',
                '🛍 دسته‌ای که فقط سرویس آماده دارد · 🌐 دستهٔ پلن‌های VPN',
            ),
            reply_markup: $keyboard,
        );
        $context->bot->answerCallbackQuery();
    }

    public function setCategory(BotContext $context, int $planId, int $categoryId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }

        $plan = $this->find($context, $planId);
        // Scoped to the tenant, because both numbers arrive in callback data — a product could
        // otherwise be filed under another shop's shelf, where its owner would never find it again.
        $category = $context->tenant->categories()->whereKey($categoryId)->first();
        if (! $plan || ! $category) {
            $context->bot->answerCallbackQuery(text: 'این مورد پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $plan->update(['category_id' => $category->id]);
        $this->more($context, $planId);
    }

    /** Every id here comes from callback data, so the tenant clause is the only scoping there is. */
    private function find(BotContext $context, int $planId): ?Plan
    {
        return $context->tenant->plans()->where('is_manual', true)->find($planId);
    }
}
