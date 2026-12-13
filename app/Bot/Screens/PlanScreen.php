<?php

namespace App\Bot\Screens;

use App\Bot\BotHandlers;
use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\PlanGroupPrice;
use App\Models\Reseller;
use App\Panels\PanelAdapterFactory;
use App\Panels\PanelType;
use App\Panels\WgPanel\WgPanelAdapter;
use App\Services\PanelNodeSyncService;
use App\Services\PanelServiceSync;
use App\Services\RefundService;
use App\Support\AdminNav;
use App\Support\ButtonColor;
use App\Support\DeliveryText;
use App\Support\DeviceLimit;
use App\Support\ForeignPrice;
use App\Support\InboundMode;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\Pager;
use App\Support\PlanLabel;
use App\Support\PlanOrder;
use App\Support\PlanStock;
use App\Support\ResetStrategy;
use App\Support\ServiceTargets;
use App\Support\Ui;
use App\Support\UserCount;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * The catalogue: what a shop sells, and on which servers.
 *
 * A plan is the shop's product — a volume, a duration, a price, and the set of nodes it may be built
 * on. Everything else in the bot points at one: an order names a plan, a discount narrows to a plan, a
 * category groups plans, a panel hosts the accounts a plan produces. That makes this the screen a
 * seller spends the most time in and the one where a mistake is most expensive, because a plan sold
 * with the wrong node set produces accounts that cannot connect.
 *
 * ── The seven-step wizard, and why it asks in that order ────────────────────────────────────
 *
 * Panel → nodes → category → name → duration → volume → price. It is not arbitrary: each answer
 * narrows the next question. The panel decides which nodes exist; the chosen nodes decide whether
 * «unlimited» is even offerable; the category supplies the default duration and the hint about what
 * the last plan on that shelf cost. Asking price first, as a flat form would, means asking it before
 * anyone knows what is being priced.
 *
 * Every step is cancelable and every step past the first can go back, because a seven-step form that
 * can only be escaped by finishing it is a form people abandon halfway and leave half-written rows
 * behind.
 */
class PlanScreen extends BotScreen
{
    /** Plans per page. Category headings and the chrome rows ride on top, well inside Telegram's limit. */
    /**
     * Rows per page on the catalogue list.
     *
     * Deliberately larger than Pager::PER_PAGE: that eight is sized for a customer's phone-sized
     * list, and this is an operator scanning what they sell. The paging MECHANICS are shared (see
     * index()); only the size differs, which is what the `$perPage` argument on every Pager helper
     * is for.
     */
    private const PAGE = 20;

    /**
     * The catalogue, grouped by category and PAGED.
     *
     * ── Why it is paged and not capped ──────────────────────────────────────────────────────
     *
     * It used to stop at thirty rows and say «⚠️ ۱ پلن دیگر در این فهرست جا نشد» — which is honest
     * and completely useless: the plan that did not fit is unreachable from anywhere. A shop with
     * thirty-one plans could not open its thirty-first («اگه میشه اینو درست کن همه پلن ها دیده بشه»),
     * and a shop with sixty could not reach half its catalogue. Stating a limit is not the same as
     * having a way past it.
     *
     * ── Grouped by category, because the category is the only thing telling two plans apart ──
     *
     * The list was `latest('id')` with a label of «name · volume · price», and the category was
     * eager-loaded and then never shown. On real catalogues that is actively dangerous: a shop here
     * has «۳۰ گیگ» in «۱ ماهه» at 75,000 AND «۳۰ گیگ» in «۶ ماهه» at 540,000, rendering as two
     * identical rows. An admin opening one to change its price could not tell which.
     *
     * A category heading per group states it once instead of on every row — and it is repeated at the
     * top of each page, because a page that opens mid-category is a list of prices belonging to
     * nothing.
     */
    /** The volume step, in the create wizard and the edit field alike — fractions are sold too. */
    private const VOLUME_PROMPT = "📦 پلن جدید\nحجم (گیگ) را بفرستید (۰ = نامحدود).\nکمتر از یک گیگ هم می‌شود: مثلاً ۰.۵ برای نیم گیگ یا ۰.۲۵ برای ۲۵۶ مگ.";

    private const VOLUME_PROMPT_EDIT = "حجم جدید (گیگ) را بفرستید (۰ = نامحدود).\nکمتر از یک گیگ هم می‌شود: مثلاً ۰.۵ برای نیم گیگ.";

    /** Hiddify keeps whole days only (PanelType::wholeDaysOnly) — said wherever an hourly length meets it. */
    private const HIDDIFY_HOURS_NOTE = "⚠️ پنل هیدیفای مدت را فقط به روز کامل نگه می‌دارد و ساعت‌ها را به بالا گرد می‌کند؛ مثلاً پلن ۱۲ ساعته روی این سرور یک روز کامل اعتبار می‌گیرد.\nپلن ساخته می‌شود؛ فقط بدانید مشتری روی هیدیفای بیشتر از برچسب پلن زمان دارد.";

    private const VOLUME_INVALID = '❌ حجم را با رقم بفرستید — عدد صحیح یا اعشاری مثل ۰.۵ (کمترین حجم ۰.۰۱ گیگ؛ ۰ برای نامحدود):';

    /** How much of a typed description is kept — the invoice has room for a paragraph, not an essay. */
    public const DESCRIPTION_MAX = 600;

    /**
     * `plans.ip_limit` is an unsigned TINYINT. Past it, MySQL refuses the write with an exception the
     * webhook cannot show — and the create wizard only writes at its LAST step, so «۳۰۰» devices
     * threw away every answer before it. No real shop sells one service to more devices than this.
     */
    private const MAX_IP_LIMIT = 255;

    /** `plans.sort_order` is an unsigned SMALLINT, capped for the same reason. */
    private const MAX_SORT = 65535;

    /**
     * A typed description as it is stored: trimmed, clamped, and «-» (or nothing) as «no description».
     *
     * One rule for the plan card's «📝 ویرایش توضیح» and for the category's «توضیح همهٔ پلن‌ها»
     * (CategoryDescriptionScreen), so a text written once for a whole shelf lands on each plan exactly
     * as it would have if the seller had typed it into every card by hand.
     */
    public static function typedDescription(string $value): ?string
    {
        $value = self::trimDescription($value);

        return ($value === '' || $value === '-') ? null : mb_substr($value, 0, self::DESCRIPTION_MAX);
    }

    /** Would typedDescription() cut this text short? So a screen can say so rather than cut silently. */
    public static function descriptionOverflows(string $value): bool
    {
        return mb_strlen(self::trimDescription($value)) > self::DESCRIPTION_MAX;
    }

    /**
     * Unicode-aware trim: a message of nothing but a no-break space or a zero-width joiner is «nothing»
     * too, instead of an invisible description on every invoice.
     */
    private static function trimDescription(string $value): string
    {
        $blank = '[\s\x{00A0}\x{200B}-\x{200F}\x{2028}\x{2029}\x{202F}\x{2060}\x{FEFF}]+';

        return (string) preg_replace("/^{$blank}|{$blank}\$/u", '', $value);
    }

    public function index(BotContext $context, int $page = 0): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }

        // «فیلتر سرور» — only the plans sold on one server. A plan belongs to a server through its
        // locations, so a plan sold on two servers appears under both, which is what «show me what
        // this server sells» means.
        $server = $this->serverFilter($context);

        $plans = $context->tenant->plans()->with('category')
            ->when($server, fn ($q) => $q->whereHas('locations', fn ($l) => $l->where('panel_id', $server->id)))
            ->get()
            // The customer's order, so the admin list reads exactly like the buy list: categories as the
            // shop arranged them, then each plan's own position (PlanOrder), ties by id. It was category
            // → duration → PRICE, and a seller comparing the two screens saw the same plans in two
            // different orders («چرا پلن‌های سمت مدیریت با سمت مشتری فرق داره؟»).
            ->sortBy([
                fn ($a, $b) => ($a->category?->sort_order ?? 999) <=> ($b->category?->sort_order ?? 999),
                fn ($a, $b) => (int) ($a->category_id ?? 0) <=> (int) ($b->category_id ?? 0),
                fn ($a, $b) => (int) $a->sort_order <=> (int) $b->sort_order,
                fn ($a, $b) => (int) $a->id <=> (int) $b->id,
            ])
            ->values();

        // Paged through Pager like every other list in the bot. This screen used to do the
        // arithmetic and draw the nav row itself — which is how it ended up being the only paginator
        // that printed the page number correctly while the shared one printed «صفحه ۰ از ۴». Two
        // implementations of one thing is two chances to get it wrong, and only one of them gets
        // fixed when somebody finds the bug.
        //
        // The page SIZE stays this screen's own: twenty, not the shared eight. An operator scanning
        // their catalogue wants to see it, and category headings eat rows that a customer's service
        // list does not have.
        $total = $plans->count();
        $page = Pager::clamp($page, $total, self::PAGE);
        $slice = $plans->slice(Pager::offset($page, self::PAGE), self::PAGE);

        $kb = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('➕ پلن جدید', callback_data: 'plannew'))
            ->addRow(InlineKeyboardButton::make('🪄 چند پلن با قیمت هر گیگ', callback_data: 'planbatch'));
        // Only where there is a choice: with one server «همه» and «that server» are the same list.
        if ($server !== null || $context->tenant->panels()->count() > 1) {
            $kb->addRow(InlineKeyboardButton::make(
                '🖥 سرور: '.($server ? Ui::label((string) $server->name, 30) : 'همه'),
                callback_data: 'aplansrvs',
            ));
        }

        $lastCategory = null;
        foreach ($slice as $p) {
            $category = $p->category?->name ?? 'بدون دسته';
            if ($category !== $lastCategory) {
                // A heading, not an action.
                $kb->addRow(Ui::inert(
                    '─── '.$category.' ───',
                ));
                $lastCategory = $category;
            }

            $vol = $p->volumeLabel();
            // EVERY row carries its own duration. It used to be printed only where the category
            // heading could not speak for the whole group, which read as an arbitrary mix: rows
            // under «یک ماهه» said «۳۰ روز» and rows under «دو ماهه» said nothing, and a category
            // named «۳ ماهه» got it in neither place because a heading whose name already holds a
            // number takes no suffix. «داخل یک ماهه روز رو مینویسه، دو ماه و سه ماهه نمینویسه …
            // همش یه جور باشه بهتره» — so it is on the row, always, and only there.
            $days = $p->hasExpiry() ? ' · '.$p->durationLabel() : '';
            $kb->addRow(InlineKeyboardButton::make(
                ($p->is_active ? '🟢' : '🔴')
                    // 🙈 / 🤝 beside the dot: a plan that is on but out of the buy list (hidden), or
                    // shown only to resellers, must not read as an ordinary on-sale plan here.
                    .($p->visibility !== 'public' && isset(self::VISIBILITY[$p->visibility]) ? self::VISIBILITY[$p->visibility][0] : '')
                    ." {$vol}{$days} · ".number_format((int) $p->price_retail).' ت'
                    // The seller's own name, but only when it says something the volume does not —
                    // «۳۰ گیگ · 30 گیگ» is noise, «ویژه · 30 گیگ» is information.
                    .($this->nameAddsInfo((string) $p->name, (float) $p->data_limit_gb) ? " · {$p->name}" : ''),
                callback_data: "aplan:{$p->id}",
            ));
        }

        Pager::addNav($kb, $total, $page, fn (int $p) => "aplanpg:{$p}", self::PAGE);

        $active = $plans->where('is_active', true)->count();

        if ($plans->isNotEmpty()) {
            $kb->addRow(InlineKeyboardButton::make('💱 تغییر گروهی قیمت‌ها', callback_data: 'bulkprice'));
            // The other bulk job, and the urgent one: a server went down and thirty plans have to
            // stop selling now. Doing it one plan at a time is thirty taps during an outage.
            //
            // Two literal addRow() calls rather than one ternary argument, so BotUiIntegrityTest's
            // source scan keeps reading each as the single-button row it actually is — folded into
            // one call it reads as a 2-up row of two labels that can never appear together.
            if ($active > 0) {
                $kb->addRow(InlineKeyboardButton::make('🔴 توقف فروش همهٔ پلن‌ها', callback_data: 'planbulk:off', style: Ui::DESTRUCTIVE));
            } else {
                $kb->addRow(InlineKeyboardButton::make('🟢 فعال‌کردن همهٔ پلن‌ها', callback_data: 'planbulk:on'));
            }
        }
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:vpn'));

        $categories = $plans->map(fn ($p) => $p->category?->name ?? '—')->unique()->count();

        $summary = [
            Ui::field('📊', 'مجموع', $total.' پلن در '.$categories.' دسته'),
            Ui::field('🟢', 'فعال', $active.' پلن'),
        ];
        if ($plans->contains(fn ($p) => $p->visibility !== 'public')) {
            $summary[] = 'ℹ️ 🙈 = مخفی از لیست خرید (تمدید باز است) · 🤝 = فقط نمایندگان';
        }
        if ($server !== null) {
            array_unshift($summary, Ui::field('🖥', 'سرور', Ui::label((string) $server->name, 40)));
            // The bulk buttons below still reach every plan in the shop. Said here, because a
            // filtered list above a button that reads «همهٔ پلن‌ها» invites reading it as «all of
            // THESE» — and one of those buttons stops selling.
            $summary[] = 'ℹ️ دکمه‌های گروهی پایین روی همهٔ پلن‌های فروشگاه اعمال می‌شوند، نه فقط این سرور.';
            if ($total === 0) {
                $summary[] = 'روی این سرور هنوز پلنی نیست.';
            }
        }
        if (($nav = Pager::label($total, $page, self::PAGE)) !== '' && $total > self::PAGE) {
            $summary[] = Ui::field('📄', 'صفحه', $nav);
        }
        $summary[] = '';
        $summary[] = '👇 برای مدیریت روی هر پلن بزنید:';

        $context->bot->editMessageText(
            text: Ui::screen('📦 پلن‌ها', ...$summary),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Where this admin keeps the server they filtered the plan list to — it survives a trip into a plan. */
    private const SERVER_FILTER = 'plan_list_panel';

    /** The server the list is filtered to, or null for every server — and null for a server since removed. */
    private function serverFilter(BotContext $context): ?Panel
    {
        $id = (int) ($context->user()->meta[self::SERVER_FILTER] ?? 0);

        return $id > 0 ? $context->tenant->panels()->find($id) : null;
    }

    /** «🖥 سرور: …» — the servers to filter by, with how many plans each one sells. */
    public function serverPicker(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }

        $current = $this->serverFilter($context);
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(($current === null ? '✅ ' : '').'همهٔ سرورها', callback_data: 'aplansrv:0'));

        foreach ($context->tenant->panels()->orderBy('id')->get() as $panel) {
            $count = $context->tenant->plans()
                ->whereHas('locations', fn ($l) => $l->where('panel_id', $panel->id))
                ->count();
            $kb->addRow(InlineKeyboardButton::make(
                ($current?->id === $panel->id ? '✅ ' : '').'🖥 '.Ui::label((string) $panel->name, 30)
                    .' · '.Num::persian((string) $count).' پلن',
                callback_data: "aplansrv:{$panel->id}",
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:plans'));

        $context->bot->editMessageText(
            text: Ui::screen('🖥 فیلتر سرور', 'پلن‌های کدام سرور نمایش داده شود؟'),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Pick a server — 0 is «every server» — and show the list from its first page. */
    public function setServerFilter(BotContext $context, int $panelId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }

        // An id from callback data is a number anybody can send; only one of this shop's own
        // servers is stored, and anything else clears the filter rather than hiding the catalogue.
        $panel = $panelId > 0 ? $context->tenant->panels()->find($panelId) : null;
        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], [self::SERVER_FILTER => $panel?->id])]);

        $this->index($context);
    }

    /**
     * Does a plan's own name tell an admin anything its volume does not?
     *
     * Sellers overwhelmingly name plans after their size — «۳۰ گیگ», «10 GB», «نامحدود» — so printing
     * both reads as a stutter and pushes the price off a narrow screen. A name like «ویژه» or
     * «پاسارگارد ۵۰ گیگ» does carry something, so it stays.
     *
     * Delegates to PlanLabel, which the customer-facing lists use for the same judgement.
     */
    private function nameAddsInfo(string $name, float $gb): bool
    {
        return PlanLabel::nameIsNews($name, $gb > 0 ? $gb : null);
    }

    /** Bulk price change across ALL plans: ± percent or ± fixed amount. */
    /**
     * @param  string  $visibility  who the plan is born for: `public`, or `reseller_only` when the
     *                              wizard was started from «📦 پلن‌های نمایندگی» (ResellerLevelScreen).
     * @param  bool  $batch  «🪄 چند پلن با قیمت هر گیگ»: the same wizard, but one duration, several
     *                       volumes and a per-gigabyte rate instead of a name, a volume and a price
     *                       (PlanBatchScreen takes over at those three steps).
     */
    public function create(BotContext $context, string $visibility = 'public', bool $batch = false): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        // Step 1: pick the SERVER/panel this plan belongs to (plans are per-panel, not general).
        $panels = $context->tenant->panels()->orderBy('id')->get();
        if ($panels->isEmpty()) {
            $context->bot->answerCallbackQuery(text: 'ابتدا یک پنل اضافه کنید.', show_alert: true);

            return;
        }
        $admin = $context->user();
        // Step one starts the wizard over, so the payload and the trail both begin empty.
        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'awaiting' => null, 'step_trail' => [],
            'plan_wizard' => array_filter([
                'visibility' => $visibility === 'reseller_only' ? 'reseller_only' : null,
                'batch' => $batch ?: null,
            ]),
        ])]);
        // Step one is replayed by «◀️ مرحله قبل» from its nav token, so a reseller plan's token names
        // the reseller entry: replaying `plannew` started the wizard over as a PUBLIC plan.
        $this->wizard->pushNav($admin, match (true) {
            $batch => 'planbatch',
            $visibility === 'reseller_only' => 'rlvlplannew',
            default => 'plannew',
        }, 1, 7);
        $kb = InlineKeyboardMarkup::make();
        foreach ($panels as $p) {
            $kb->addRow(InlineKeyboardButton::make('🖥 '.$p->name, callback_data: "planp:{$p->id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel'));
        $context->bot->editMessageText(
            text: $this->steps->prompt(match (true) {
                $batch => "🪄 چند پلن با قیمت هر گیگ\nچند پلن هم‌مدت با حجم‌های مختلف می‌سازید و قیمت هر کدام از «حجم × قیمت هر گیگ» درمی‌آید.\n\nاین پلن‌ها روی کدام پنل ساخته شوند؟",
                $visibility === 'reseller_only' => "🤝 پلن نمایندگی جدید (فقط نماینده‌ها می‌بینند)\nاین پلن روی کدام پنل ساخته شود؟",
                default => "📦 پلن جدید\nاین پلن روی کدام پنل ساخته شود؟",
            }, 1, 7),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * Step 2 — WHICH of the panel's inbounds this plan sells on.
     *
     * Before this step existed, the wizard attached every sale-enabled location the panel had, so
     * "a plan for inbound 1 and another for inbound 2" was not expressible at creation time at all:
     * both plans came out attached to both inbounds, and the admin had to know to go back into the
     * locations screen and untick. The panel choice on its own was never enough information.
     */
    public function pickPanel(BotContext $context, int $panelId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $panel = $context->tenant->panels()->find($panelId);
        if (! $panel) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        // Checked here rather than three steps later, so the admin is not asked for a name, a
        // duration and a price before finding out the catalog cannot hold the plan.
        if ($context->tenant->categories()->count() === 0) {
            $context->bot->answerCallbackQuery(text: 'ابتدا یک دسته بسازید.', show_alert: true);

            return;
        }

        $u = $context->user();
        $w = $u->meta['plan_wizard'] ?? [];
        // MERGE, so stepping back here to change the panel does not silently erase the name, volume
        // and price the admin has already typed further down the wizard.
        $w['panel_id'] = $panelId;
        // Default to all of the panel's sellable locations — the behaviour before this step existed —
        // but drop any carried over from a different panel after a step-back.
        $available = $this->wizardLocationChoices($context, $panelId)->pluck('id')->all();
        $kept = array_values(array_intersect(array_map('intval', (array) ($w['location_ids'] ?? [])), $available));
        $w['location_ids'] = ($kept !== [] && ($w['panel_id_for_locs'] ?? null) === $panelId) ? $kept : $available;
        $w['panel_id_for_locs'] = $panelId;
        $u->update(['meta' => array_merge($u->meta ?? [], ['plan_wizard' => $w])]);

        $this->wizard->pushNav($u->fresh() ?? $u, 'planp:'.$panelId, 2, 7);
        $this->locationPicker($context);
    }

    /** The panel's sellable locations, in the admin's own order. */
    private function wizardLocationChoices(BotContext $context, int $panelId)
    {
        return $context->tenant->locations()
            ->where('panel_id', $panelId)
            ->where('sale_enabled', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /** Draw step 2. Re-entered by every toggle and by «◀️ مرحله قبل» from step 3. */
    public function locationPicker(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $u = $context->user();
        $w = $u->meta['plan_wizard'] ?? [];
        $panel = $context->tenant->panels()->find((int) ($w['panel_id'] ?? 0));
        if (! $panel) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $choices = $this->wizardLocationChoices($context, $panel->id);
        $term = PanelNodeSyncService::resourceTerm($panel);

        // A panel with nothing sellable cannot carry a plan, and saying so here beats letting the
        // admin finish six more steps and receive an unsellable plan.
        if ($choices->isEmpty()) {
            $context->bot->editMessageText(
                text: "📦 پلن جدید — پنل «{$panel->name}»\n━━━━━━━━━━━━━━\n"
                    ."⚠️ این پنل هیچ {$term} قابل‌فروشی ندارد، پس پلنی روی آن ساخته نمی‌شود.\n\n"
                    .'ابتدا از «مدیریت ربات ← پنل‌ها» لوکیشن‌های این پنل را همگام‌سازی و فروششان را روشن کنید.',
                reply_markup: InlineKeyboardMarkup::make()
                    ->addRow(InlineKeyboardButton::make('🧩 لوکیشن‌های این پنل', callback_data: "panelloc:{$panel->id}"))
                    ->addRow(
                        InlineKeyboardButton::make('◀️ مرحله قبل', callback_data: 'wizback'),
                        InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel'),
                    ),
            );
            $context->bot->answerCallbackQuery();

            return;
        }

        $on = array_map('intval', (array) ($w['location_ids'] ?? []));
        $kb = InlineKeyboardMarkup::make();
        foreach ($choices as $loc) {
            $mark = in_array((int) $loc->id, $on, true) ? '✅ ' : '⬜️ ';
            // The panel-side id is on the row on purpose: it is what the admin matches against
            // their own panel when they mean "this plan sells on inbound 2".
            $kb->addRow(InlineKeyboardButton::make(
                $mark.trim(($loc->flag ?? '').' '.$loc->name)." · {$term} {$loc->external_ref}",
                callback_data: "planwloc:{$loc->id}",
            ));
        }
        if ($choices->count() > 1) {
            $kb->addRow(
                InlineKeyboardButton::make('✅ همه', callback_data: 'planwlocall:1'),
                InlineKeyboardButton::make('⬜️ هیچ‌کدام', callback_data: 'planwlocall:0'),
            );
        }
        $kb->addRow(InlineKeyboardButton::make('▶️ ادامه', callback_data: 'planwlocok', style: Ui::CONFIRM))
            ->addRow(
                InlineKeyboardButton::make('◀️ مرحله قبل', callback_data: 'wizback'),
                InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel'),
            );

        $count = count($on);
        $context->bot->editMessageText(
            text: $this->steps->prompt(
                "📦 پلن جدید — پنل «{$panel->name}»\n"
                    ."این پلن روی کدام {$term} فروخته شود؟\n\n"
                    ."✅ انتخاب‌شده: {$count} از ".$choices->count()."\n"
                    .$this->allInboundsCaveat($panel, $term),
                2,
                7,
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * What selecting more than one location actually does — which is the panel's «📡 لوکیشن سرویس»
     * mode, and a different thing in each of its three positions.
     *
     * This screen used to describe only one of them, and the wrong one was the default: it said «هر
     * سرویس روی یکی از آن‌ها ساخته می‌شود» — true — while the seller read the ticks as «build on
     * these» and got one config for five ticks. The sentence has to name the mode, because the ticks
     * on this screen mean nothing on their own.
     */
    private function allInboundsCaveat(Panel $panel, string $term): string
    {
        // A stale mode in the meta of a panel that cannot fan out — an alireza0 panel copied from
        // another, say — would otherwise be described as doing something its adapter refuses.
        if (! $panel->supportsAllNodes()) {
            return 'این پنل فقط یک لوکیشن برای هر سرویس می‌پذیرد؛ اگر بیش از یکی را انتخاب کنید، '
                .'بقیه نقش پشتیبان دارند (اگر اولی در دسترس نباشد).';
        }

        // No parse mode on these screens, so emphasis is «guillemets», not HTML. And the sentences
        // pluralise «لوکیشن», never the panel's own term — «گروه» needs a ZWNJ before «ها» and
        // «تگ اینباند» does not, so pluralising $term produced misspelt Persian on two of the three.
        return match (InboundMode::of($panel)) {
            InboundMode::PLAN => '📦 حالت این پنل «همهٔ تیک‌های پلن» است: مشتری برای هر لوکیشنی که '
                .'همین‌جا ✅ کرده‌اید یک کانفیگ می‌گیرد.',
            InboundMode::ALL => "⚠️ حالت این پنل «همهٔ لوکیشن‌های پنل» است:\n"
                .'هر سرویس روی همهٔ لوکیشن‌های فعالِ این پنل ساخته می‌شود — حتی آن‌هایی که اینجا ✅ نکرده‌اید. '
                ."پس این تیک‌ها فقط تعیین می‌کنند سرویس روی کدام لوکیشن ثبت و از کدام فروخته شود.\n"
                ."برای اینکه هر پلن فقط روی {$term} خودش ساخته شود، از «پنل‌ها ← این پنل ← تنظیمات پیشرفته ← "
                .'📡 لوکیشن سرویس» گزینهٔ «همهٔ تیک‌های پلن» را انتخاب کنید.',
            // The seller placed the whole panel themselves: the ticks here only say «sold from it».
            InboundMode::FIXED => "📌 حالت این پنل «لوکیشن ثابت» است:\n"
                .'هر سرویس این پنل، از هر پلنی، روی '
                .(($names = InboundMode::fixedNames($panel)) !== [] ? implode('، ', $names) : 'لوکیشن‌های انتخاب‌شدهٔ پنل')
                .' ساخته می‌شود. ✅‌های این صفحه فقط یعنی «این پلن از این پنل فروخته شود».',
            InboundMode::TEMPLATE => "👤 حالت این پنل «مثل کاربر الگو» است:\n"
                .'هر سرویس این پنل روی همان لوکیشن‌هایی ساخته می‌شود که کاربر «'.(InboundMode::template($panel) ?? '—')
                .'» در پنل دارد. ✅‌های این صفحه فقط یعنی «این پلن از این پنل فروخته شود».',
            default => '📍 حالت این پنل «یک لوکیشن» است: هرچند تیک بزنید، مشتری ۱ کانفیگ می‌گیرد — '
                ."ربات اولی را برمی‌دارد و بقیه فقط جایگزینِ هنگام خطا هستند.\n"
                .'برای اینکه مشتری روی همهٔ ✅‌های این صفحه کانفیگ بگیرد، از «پنل‌ها ← این پنل ← تنظیمات '
                .'پیشرفته ← 📡 لوکیشن سرویس» گزینهٔ «همهٔ تیک‌های پلن» را انتخاب کنید.',
        };
    }

    public function toggleWizardLocation(BotContext $context, int $locId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $u = $context->user();
        $w = $u->meta['plan_wizard'] ?? [];
        $panelId = (int) ($w['panel_id'] ?? 0);
        // Only a location of the panel chosen in step 1 — a crafted callback must not attach a plan
        // to some other panel's location behind the admin's back.
        if (! $this->wizardLocationChoices($context, $panelId)->contains('id', $locId)) {
            $context->bot->answerCallbackQuery(text: 'این لوکیشن برای این پنل معتبر نیست.', show_alert: true);

            return;
        }
        $on = array_map('intval', (array) ($w['location_ids'] ?? []));
        $w['location_ids'] = in_array($locId, $on, true)
            ? array_values(array_diff($on, [$locId]))
            : array_values(array_unique([...$on, $locId]));
        $u->update(['meta' => array_merge($u->meta ?? [], ['plan_wizard' => $w])]);

        $this->locationPicker($context);
    }

    public function bulkWizardLocations(BotContext $context, bool $on): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $u = $context->user();
        $w = $u->meta['plan_wizard'] ?? [];
        $w['location_ids'] = $on
            ? $this->wizardLocationChoices($context, (int) ($w['panel_id'] ?? 0))->pluck('id')->map(fn ($v) => (int) $v)->all()
            : [];
        $u->update(['meta' => array_merge($u->meta ?? [], ['plan_wizard' => $w])]);

        $this->locationPicker($context);
    }

    /** Step 2 → 3: at least one location, then the category picker. */
    public function locationsDone(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $u = $context->user();
        $w = $u->meta['plan_wizard'] ?? [];
        if ((array) ($w['location_ids'] ?? []) === []) {
            $context->bot->answerCallbackQuery(
                text: 'حداقل یک لوکیشن را انتخاب کنید؛ پلنی بدون لوکیشن قابل فروش نیست.',
                show_alert: true,
            );

            return;
        }
        $this->wizard->pushNav($u, 'planwcat', 3, 7);
        $this->categoryPicker($context);
    }

    /** Draw step 3 (category). Re-entered by «◀️ مرحله قبل» from step 4. */
    public function categoryPicker(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $u = $context->user();
        $panel = $context->tenant->panels()->find((int) ($u->meta['plan_wizard']['panel_id'] ?? 0));
        $cats = $context->tenant->categories()->orderBy('sort_order')->get();
        if ($cats->isEmpty()) {
            $context->bot->answerCallbackQuery(text: 'ابتدا یک دسته بسازید.', show_alert: true);

            return;
        }
        $kb = InlineKeyboardMarkup::make();
        foreach ($cats as $c) {
            $kb->addRow(InlineKeyboardButton::make(
                trim(($c->icon ?? '').' '.$c->name),
                callback_data: "plancat:{$c->id}",
            ));
        }
        $kb->addRow(
            InlineKeyboardButton::make('◀️ مرحله قبل', callback_data: 'wizback'),
            InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel'),
        );
        $context->bot->editMessageText(
            text: $this->steps->prompt('📦 پلن جدید — پنل «'.($panel?->name ?? '—')."»\nدسته را انتخاب کنید:", 3, 7),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function pickCategory(BotContext $context, int $catId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $cat = $context->tenant->categories()->find($catId);
        if (! $cat) {
            $context->bot->answerCallbackQuery(text: 'این دسته پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $u = $context->user();

        // Merge (keep the panel and the locations chosen in steps 1–2).
        $wiz = array_merge($u->meta['plan_wizard'] ?? [], ['category_id' => $catId, 'default_dur' => (int) $cat->default_duration_days]);
        $u->update(['meta' => array_merge($u->meta ?? [], ['plan_wizard' => $wiz])]);
        // A batch names each plan after its own volume, so there is no name to ask: straight on to
        // the duration, which every plan of the batch shares.
        if (! empty($wiz['batch'])) {
            $this->wizard->pushNav($u->fresh() ?? $u, 'pbunit', 4, 7);
            $this->askDurationUnit($context, $u->fresh() ?? $u, $wiz, edit: true);

            return;
        }
        $this->ask(
            $context, $u->fresh() ?? $u, 'planname', "📦 پلن جدید\nنام پلن را بفرستید (مثال: ۵۰ گیگ):", 4, 7, edit: true);
    }

    public function saveName(BotContext $context, BotUser $admin, string $name): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $w = array_merge($admin->meta['plan_wizard'] ?? [], ['name' => Ui::label($name)]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['plan_wizard' => $w])]);

        $this->askDurationUnit($context, $admin, $w);
    }

    /** `pbunit` — «◀️ مرحله قبل» back onto a batch's unit picker. */
    public function durationUnitStep(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $u = $context->user();
        $w = $u->meta['plan_wizard'] ?? [];
        if (empty($w['category_id'])) {
            $context->bot->answerCallbackQuery(text: 'این ساخت پلن منقضی شده؛ لطفاً از ابتدا بسازید.', show_alert: true);

            return;
        }
        $this->askDurationUnit($context, $u, $w, edit: true);
    }

    /**
     * Days or hours — a callback step, because a unit is a choice between two things and not
     * something to be typed. Armed as `plandurunit` all the same, so a seller who ignores the
     * buttons and just sends «۳۰» gets a thirty-day plan exactly as before hours existed.
     *
     * Drawn after the name, or — in a batch, which has no name — straight after the category, where
     * it is a replayable step of its own (`pbunit`) and so carries «◀️ مرحله قبل».
     *
     * @param  array<string,mixed>  $w  the wizard bag
     */
    public function askDurationUnit(BotContext $context, BotUser $admin, array $w, bool $edit = false): void
    {
        $this->wizard->arm($admin, 'plandurunit');
        $batch = ! empty($w['batch']);
        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('📅 روز', callback_data: 'planunit:d'),
                InlineKeyboardButton::make('⏱ ساعت', callback_data: 'planunit:h'),
                InlineKeyboardButton::make('♾ بدون انقضا', callback_data: 'planunit:n'),
            );
        $kb->addRow(...($batch
            ? [InlineKeyboardButton::make('◀️ مرحله قبل', callback_data: 'wizback'), InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel')]
            : [InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel')]));
        $text = ($batch ? "(۴ از ۷)\n🪄 چند پلن با قیمت هر گیگ\n⏳ مدت این پلن‌ها (همه یک مدت دارند) را به «روز» می‌دهید یا به «ساعت»؟ یا «بدون انقضا» است؟\n\n"
                : "(۵ از ۸)\n📦 پلن جدید\n⏳ مدت این پلن را به «روز» می‌دهید یا به «ساعت»؟ یا «بدون انقضا» است؟\n\n")
            .'ℹ️ می‌توانید همین حالا تعداد روز را هم بفرستید (پیش‌فرض دسته: '
            .Num::persian((string) (int) ($w['default_dur'] ?? 30)).' روز).';
        if ($edit) {
            $context->bot->editMessageText(text: $text, reply_markup: $kb);
            $context->bot->answerCallbackQuery();

            return;
        }
        $context->bot->sendMessage(text: $text, reply_markup: $kb);
    }

    /**
     * «📅 روز» / «⏱ ساعت» — the unit the plan's length is given in, then the number itself.
     *
     * An hour-long plan is a real product («۱۲ ساعته»), and before this the only way to sell one was
     * a one-day plan the customer got twice the time on.
     */
    public function pickDurationUnit(BotContext $context, string $unit): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $u = $context->user();
        $w = $u->meta['plan_wizard'] ?? [];
        if (empty($w['category_id']) || (empty($w['name']) && empty($w['batch']))) {
            $context->bot->answerCallbackQuery(text: 'این ساخت پلن منقضی شده؛ لطفاً از ابتدا بسازید.', show_alert: true);

            return;
        }

        // «♾ بدون انقضا» is the zero-day answer the days prompt has always taken («۰ = بدون انقضا»),
        // put on a button: a seller had to know that zero meant «never» to sell a plan on volume.
        if ($unit === 'n') {
            $context->bot->answerCallbackQuery();
            $this->saveDuration($context, $u, '0');

            return;
        }

        if ($unit === 'h') {
            $this->ask($context, $u, 'plandurh', "📦 پلن جدید\n⏱ مدت را به ساعت بفرستید (مثلاً ۱۲ یا ۳۶):", 5, 8, edit: true);

            return;
        }

        $this->ask($context, $u, 'plandur', $this->daysPrompt($w), 5, 8, edit: true);
    }

    private function daysPrompt(array $w): string
    {
        return "📦 پلن جدید\n📅 مدت را به روز بفرستید.\n«-» بفرستید تا پیش‌فرض دسته ("
            .Num::persian((string) (int) ($w['default_dur'] ?? 30)).' روز) استفاده شود:';
    }

    public function saveDuration(BotContext $context, BotUser $admin, string $dur): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $w = $admin->meta['plan_wizard'] ?? [];
        // «۱٫۵» is a day and a half, which the digit filter below read as FIFTEEN days. Now that a
        // length can be given in hours there is an honest way to say it, so the answer is refused and
        // the seller is pointed at it.
        if (Num::hasFraction($dur)) {
            $this->reask($context, $admin, 'plandur', '❌ تعداد روز باید عدد صحیح باشد. برای «یک روز و نیم» ساخت پلن را با واحد «⏱ ساعت» و عدد ۳۶ بزنید، یا تعداد روز را بفرستید:');

            return;
        }
        // «-» takes the category's default, as the prompt says. Anything else without a digit in it
        // is asked again: «سی روز» or a stray emoji used to become the default silently, and the
        // seller found out from the plan list. «۰» is asked again too rather than quietly made one day.
        $useDefault = in_array(trim($dur), ['-', '–', '—'], true);
        $digits = $useDefault ? '' : (string) Num::wholeOrNull($dur); // accept Persian/Arabic numerals
        if (! $useDefault && $digits === '') {
            $this->reask($context, $admin, 'plandur', '❌ تعداد روز را با رقم بفرستید (مثلاً ۳۰؛ ۰ = بدون انقضا)، یا «-» برای پیش‌فرض دسته ('
                .Num::persian((string) (int) ($w['default_dur'] ?? 30)).' روز):');

            return;
        }
        // «۰» is «بدون انقضا» — a service that never runs out of time, sold on volume. Provisioning
        // already builds one with no expiry (ProvisioningService: no duration, no date).
        $w['duration'] = $digits !== ''
            ? min(Plan::MAX_DAYS, max(0, (int) $digits))
            : min(Plan::MAX_DAYS, max(1, (int) ($w['default_dur'] ?? 30)));
        // One answer per unit: a length in days replaces one given in hours, never sits beside it.
        unset($w['duration_h']);

        // Days typed straight at the unit picker skipped the days prompt, so it is not on the trail
        // yet; recorded here so «◀️ مرحله قبل» from the volume step lands on it, as it always has.
        $trail = $this->wizard->trail($admin);
        $last = end($trail) ?: null;
        $meta = ['plan_wizard' => $w];
        if (! is_array($last) || $last['s'] !== 'plandur') {
            $meta['step_trail'] = $this->wizard->push($trail, 'plandur', $this->daysPrompt($w), 5, 8);
        }
        $admin->update(['meta' => array_merge($admin->meta ?? [], $meta)]);
        $this->askVolume($context, $admin, $w);
    }

    /** «۳۶» at the hours step: one day and twelve hours, stored the way splitHours() says. */
    public function saveDurationHours(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'catalog')) {
            return;
        }
        // A fraction is refused, not stripped: intOrNull() reads «۱٫۵» as fifteen hours.
        $hours = Num::wholeOrNull($text);
        if ($hours === null || $hours < 1 || $hours > Plan::MAX_DAYS * 24) {
            $this->reask($context, $admin, 'plandurh', '❌ تعداد ساعت را با رقم بفرستید — دست‌کم ۱ ساعت (مثلاً ۱۲):');

            return;
        }
        // Kept as ONE answer — the whole length in hours — and split into the two columns only when
        // the plan is written (Plan::splitHours).
        $w = $admin->meta['plan_wizard'] ?? [];
        unset($w['duration']);
        $w['duration_h'] = $hours;
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['plan_wizard' => $w])]);
        // Said, not refused: the seller may sell the plan on other servers too, and on this one it
        // simply gives the customer more than the label says.
        $panel = $context->tenant->panels()->find((int) ($w['panel_id'] ?? 0));
        if ($hours % 24 !== 0 && $panel && PanelType::wholeDaysOnly((string) $panel->type)) {
            $context->bot->sendMessage(text: self::HIDDIFY_HOURS_NOTE);
        }
        $this->askVolume($context, $admin, $w);
    }

    /** The volume step, reached from either unit of duration. */
    private function askVolume(BotContext $context, BotUser $admin, array $w): void
    {
        // A batch picks several volumes from a keyboard instead of typing one.
        if (! empty($w['batch'])) {
            app(PlanBatchScreen::class)->volumes($context, $admin->fresh() ?? $admin);

            return;
        }
        $this->ask(
            $context,
            $admin->fresh() ?? $admin,
            'plangb',
            $this->stepHint($context, $w, self::VOLUME_PROMPT, 'gb'),
            6,
            8,
        );
    }

    public function saveVolume(BotContext $context, BotUser $admin, string $gb): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        // 0 GB means unlimited for a plan, so a non-number became «unlimited» at whatever price the
        // admin typed next. The most-used wizard in the bot, and the mistake is invisible: the plan
        // looks published and correct until a customer buys uncapped traffic.
        //
        // Read as a DECIMAL: «0.5» is half a gigabyte. intOrNull() stripped the point and saved it
        // as a five-gig plan.
        $gbValue = Plan::parseVolume($gb);
        if ($gbValue === null) {
            $this->wizard->arm($admin, 'plangb');
            $context->bot->sendMessage(text: self::VOLUME_INVALID, reply_markup: $this->stepKeyboard($admin));

            return;
        }
        $w = array_merge($admin->meta['plan_wizard'] ?? [], ['gb' => $gbValue]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['plan_wizard' => $w])]);
        $this->askIpLimit($context, $admin->fresh() ?? $admin, $w);
    }

    /**
     * The device-limit step — after the typed volume, or after a batch's volume picker (`edit`).
     *
     * @param  array<string,mixed>  $w  the wizard bag
     */
    public function askIpLimit(BotContext $context, BotUser $admin, array $w, bool $edit = false): void
    {
        // The panel was chosen at step 1, so this can say whether THAT server enforces the cap
        // instead of listing the general rule and leaving the seller to place themselves in it.
        $chosen = $context->tenant->panels()->find((int) ($w['panel_id'] ?? 0));
        $this->ask(
            $context,
            $admin,
            'planiplimit',
            // «مثال: «۱» یعنی «۳۰ گیگ، تک‌کاربره»» named a volume this plan may not have and read as
            // one long clause. What the seller needs is what each number DOES, one per line.
            (! empty($w['batch']) ? "🪄 چند پلن با قیمت هر گیگ\n" : "📦 پلن جدید\n")
                ."🔌 حداکثر اتصال هم‌زمان\nهر سرویسِ این پلن هم‌زمان روی چند دستگاه کار کند؟\n\n"
                ."عدد را بفرستید:\n"
                ."• ۰ = بدون محدودیت\n"
                ."• ۱ = تک‌کاربره (فقط یک دستگاه در یک زمان)\n"
                ."• ۲ یا بیشتر = همان تعداد دستگاه هم‌زمان\n\n"
                .DeviceLimit::hint($chosen ? [$chosen] : []),
            7,
            8,
            edit: $edit,
        );
    }

    /**
     * «حداکثر اتصال هم‌زمان» — how many devices may use one service at once.
     *
     * A step of its own because it is part of what is being SOLD: «۳۰ گیگ» and «۳۰ گیگ تک‌کاربره»
     * are two products at two prices, and every seller in this market lists both. The column and the
     * provisioning already existed — ProvisioningService stamps `plan->ip_limit` onto every account
     * it creates — so the only thing missing was somewhere to say it. It was reachable from the
     * Filament panel and from nowhere in the bot, which is where plans are actually made.
     *
     * Zero is stored as zero, not null: on the x-ui family 0 IS «unlimited», so the seller's «no
     * limit» and the panel's «no limit» are the same value rather than two conventions.
     */
    public function saveIpLimit(BotContext $context, BotUser $admin, string $limit): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $value = Num::intOrNull($limit);
        if ($value === null || $value > self::MAX_IP_LIMIT) {
            $this->wizard->arm($admin, 'planiplimit');
            $context->bot->sendMessage(
                text: $value === null
                    ? '❌ این یک عدد نیست. تعداد اتصال هم‌زمان را با رقم بفرستید (۰ = بدون محدودیت):'
                    : '❌ حداکثر '.Num::persian((string) self::MAX_IP_LIMIT).' دستگاه. عدد را دوباره بفرستید (۰ = بدون محدودیت):',
                reply_markup: $this->stepKeyboard($admin),
            );

            return;
        }

        $w = array_merge($admin->meta['plan_wizard'] ?? [], ['ip_limit' => max(0, $value)]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['plan_wizard' => $w])]);

        // «نوع ریست حجم» — a callback step between this and the price, drawn only when the chosen
        // panel can refill a cap and there IS a cap to refill. Otherwise straight on to the price.
        if (app(PlanResetScreen::class)->offerInWizard($context, $admin->fresh() ?? $admin, $w)) {
            return;
        }

        $this->askPrice($context, $admin->fresh() ?? $admin, $w);
    }

    /**
     * The last step of the create wizard — reached from the device-limit step, or from the reset
     * picker between them (PlanResetScreen), which is why it is its own method.
     *
     * @param  array<string,mixed>  $w  the wizard bag
     */
    public function askPrice(BotContext $context, BotUser $admin, array $w, bool $edit = false): void
    {
        // A batch is priced by the gigabyte: one rate, every volume's price follows from it.
        if (! empty($w['batch'])) {
            app(PlanBatchScreen::class)->askRate($context, $admin, $w, $edit);

            return;
        }
        $this->ask(
            $context,
            $admin,
            'planprice',
            $this->stepHint($context, $w, "📦 پلن جدید\nقیمت (تومان) را بفرستید:", 'price'),
            8,
            8,
            edit: $edit,
        );
    }

    /**
     * Show what the last plan in this category used, so the common case is one keystroke.
     *
     * Sellers add plans in families — the same size at three durations, or the same duration at three
     * sizes — so the value they want is almost always the previous one or a round number near it.
     * Naming it in the prompt beats an empty box, and it costs one indexed lookup the wizard is
     * already paying for elsewhere.
     */
    private function stepHint(BotContext $context, array $wizard, string $prompt, string $field): string
    {
        $categoryId = (int) ($wizard['category_id'] ?? 0);
        if ($categoryId <= 0) {
            return $prompt;
        }

        $last = Plan::where('tenant_id', $context->tenant->id)
            ->where('category_id', $categoryId)
            ->latest('id')
            ->first(['data_limit_gb', 'price_retail']);

        if (! $last) {
            return $prompt;
        }

        if ($field === 'gb') {
            $gb = (float) ($last->data_limit_gb ?? 0);

            return $prompt."\n💡 پلن قبلی این دسته: ".($gb > 0 ? Num::persian(Ui::gb($gb)).' گیگ' : 'نامحدود');
        }

        $price = (int) ($last->price_retail ?? 0);
        if ($price <= 0) {
            return $prompt;
        }

        return $prompt."\n💡 قیمت پلن قبلی این دسته: ".Num::persian(number_format($price)).' تومان';
    }

    public function savePrice(BotContext $context, BotUser $admin, string $price): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $w = $admin->meta['plan_wizard'] ?? [];
        if (empty($w['category_id']) || empty($w['name'])) {
            $context->bot->sendMessage(text: 'اطلاعات پلن ناقص است؛ لطفاً از ابتدا بسازید.', reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:plans')));

            return;
        }
        // Accept Persian/Arabic numerals; keep the wizard alive on a bad price instead of
        // silently dropping to the /start fallback.
        $digits = preg_replace('/\D+/', '', Num::normalize($price));
        if ($digits === '') {
            $this->wizard->arm($admin, 'planprice');
            $context->bot->sendMessage(text: '❌ این یک عدد نیست. قیمت را به تومان و فقط با رقم بفرستید:', reply_markup: $this->stepKeyboard($admin));

            return;
        }
        $priceInt = (int) $digits;
        // The category was chosen five steps ago and may have been deleted since — by another admin,
        // or in another chat. `plans.category_id` is a foreign key, so writing it anyway threw and
        // took every answer with it, unanswered.
        $category = $context->tenant->categories()->find((int) $w['category_id']);
        if (! $category) {
            $admin->update(['meta' => array_merge($admin->meta ?? [], ['plan_wizard' => null])]);
            $context->bot->sendMessage(
                text: 'دسته‌ای که برای این پلن انتخاب کرده بودید در این فاصله حذف شده است؛ پلن ساخته نشد. لطفاً از ابتدا بسازید.',
                reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:plans')),
            );

            return;
        }
        [$plan, $locationIds] = $this->createFromWizard($context, $w, $category, (string) $w['name'], (float) ($w['gb'] ?? 0), $priceInt);
        $protocols = (array) $plan->protocols;
        $panelName = $context->tenant->panels()->where('id', (int) ($w['panel_id'] ?? 0))->value('name') ?? '—';

        $admin->update(['meta' => array_merge($admin->meta ?? [], ['plan_wizard' => null])]);
        $context->bot->sendMessage(
            text: "✅ پلن «{$w['name']}» روی پنل «{$panelName}» به قیمت ".number_format($priceInt).' تومان ساخته شد.'
                ."\n⏳ مدت: ".$plan->durationLabel()
                ."\n🔌 پروتکل‌ها: ".implode('، ', $protocols)
                .($plan->visibility === 'reseller_only' ? "\n🤝 فقط نماینده‌ها این پلن را می‌بینند؛ قیمتشان از «💲 سطح‌های قیمت» می‌آید." : '')
                .((int) ($w['ip_limit'] ?? 0) > 0 ? "\n🔌 اتصال هم‌زمان: ".Num::persian((string) (int) $w['ip_limit']).' دستگاه' : '').
                ($locationIds ? '' : "\n\n⚠️ این پنل هیچ لوکیشنی ندارد؛ ابتدا از مدیریت پنل، لوکیشن‌های آن را همگام یا اضافه و فعال کنید."),
            reply_markup: InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('🧩 لوکیشن‌های فروش این پلن', callback_data: "planloc:{$plan->id}"),
            )->addRow(
                InlineKeyboardButton::make('🔌 پروتکل‌ها', callback_data: "planproto:{$plan->id}"),
            )->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:plans')),
        );
    }

    /**
     * Write one plan from the create wizard's bag — the single plan of «➕ پلن جدید», or each plan of a
     * «🪄 چند پلن» batch (PlanBatchScreen), which differ only in name, volume and price. One writer,
     * so a batch plan inherits protocols, locations and its place on the shelf exactly as a plan made
     * by hand does.
     *
     * @param  array<string,mixed>  $w  the wizard bag
     * @return array{0:Plan, 1:list<int>} the plan, and the locations it was bound to
     */
    public function createFromWizard(BotContext $context, array $w, Category $category, string $name, float $gb, int $price): array
    {
        // Inherit the last plan in this category rather than inventing vless+vmess: a shop that
        // sells only VLESS (or has already toggled Trojan on) would otherwise have to visit every
        // new plan's protocol screen to undo a default they never picked. No previous plan → VLESS
        // alone, which is what provision falls back to anyway.
        $lastProtocols = Plan::where('tenant_id', $context->tenant->id)
            ->where('category_id', $w['category_id'])
            ->latest('id')
            ->value('protocols');
        $protocols = is_array($lastProtocols) && $lastProtocols !== [] ? array_values($lastProtocols) : ['vless'];
        // An hourly length arrives as one figure in hours; a daily one as days.
        [$days, $extraHours] = (int) ($w['duration_h'] ?? 0) > 0
            ? Plan::splitHours((int) $w['duration_h'])
            : [(int) ($w['duration'] ?? 30), 0];
        $plan = Plan::create([
            'tenant_id' => $context->tenant->id,
            'category_id' => $w['category_id'],
            'name' => $name,
            'duration_days' => $days,
            // Extra hours on top of the days — null (not 0) on a whole-day plan, like every plan
            // that predates hour-long ones.
            'duration_hours' => $extraHours ?: null,
            // Float, never int: an (int) here saved a half-gigabyte plan as «unlimited».
            'data_limit_gb' => $gb > 0 ? round($gb, 3) : null,
            'ip_limit' => max(0, (int) ($w['ip_limit'] ?? 0)),
            // «نوع ریست حجم» from the wizard's callback step; null when it was never offered.
            'data_reset' => ResetStrategy::normalize($w['data_reset'] ?? null),
            'protocols' => $protocols,
            'price_retail' => $price,
            // `reseller_only` when the wizard was started from «📦 پلن‌های نمایندگی».
            'visibility' => ($w['visibility'] ?? null) === 'reseller_only' ? 'reseller_only' : 'public',
            'is_active' => true,
            // After everything already in this category — the one placement that cannot disturb an
            // arrangement the seller has already made. Every plan used to be born at 0, which is how
            // the whole catalogue ended up in one tie the database broke however it liked.
            'sort_order' => PlanOrder::nextFor($context->tenant->id, (int) $w['category_id'] ?: null),
        ]);

        // Bind the plan to exactly the locations picked in step 2 — re-checked against the panel,
        // because a location can be deleted or taken off sale while the admin is still typing.
        $panelId = (int) ($w['panel_id'] ?? 0);
        $eligible = $this->wizardLocationChoices($context, $panelId)->pluck('id')->map(fn ($v) => (int) $v)->all();
        $locationIds = array_values(array_intersect(array_map('intval', (array) ($w['location_ids'] ?? [])), $eligible));
        if (! $locationIds && $panelId) {
            // Everything chosen has since gone; fall back to whatever the panel still sells rather
            // than saving a plan bound to nothing.
            $locationIds = $eligible ?: $context->tenant->locations()->where('panel_id', $panelId)->pluck('id')->all();
        }
        if ($locationIds) {
            $plan->locations()->syncWithoutDetaching(array_fill_keys($locationIds, ['price_delta' => 0]));
        }

        return [$plan, $locationIds];
    }

    /**
     * The plan's locations, named, grouped by panel, and carrying the panel-side id.
     *
     * A bare count («🧩 لوکیشن‌ها: ۲») was the only thing this screen said about where a plan sells,
     * so «this plan is on inbound 1, that one on inbound 2» could not be read off it at all — the
     * admin had to open the locations screen and compare ticks. The external_ref is the id they see
     * in their own panel, which is what makes the line answer the question.
     */
    private function locationsLine(Plan $plan): string
    {
        $locs = $plan->locations()->with('panel')->orderBy('panel_id')->orderBy('sort_order')->orderBy('locations.id')->get();

        if ($locs->isEmpty()) {
            return "🧩 لوکیشن‌ها: ⚠️ هیچ — این پلن قابل فروش نیست\n";
        }

        $groups = [];
        foreach ($locs->groupBy('panel_id') as $rows) {
            $panel = $rows->first()->panel;
            $term = PanelNodeSyncService::resourceTerm($panel);
            // Cap the detail: a ten-inbound panel would otherwise push the rest of the screen out.
            $names = $rows->take(4)->map(
                // 🔴/⚫️ named on the card too: a tick whose sale is off is still attached, still
                // listed, and still sells nothing — so the card must not read as five live servers.
                fn ($l) => trim(($l->flag ?? '').' '.$l->name).' ('.$term.' '.$l->external_ref.')'
                    .match (true) {
                        $l->sync_status === 'missing' => ' ⚫️',
                        ! $l->sale_enabled => ' 🔴',
                        default => '',
                    }
            )->all();
            if ($rows->count() > 4) {
                $names[] = '+'.($rows->count() - 4);
            }
            $groups[] = '  • '.($panel?->name ?? 'بدون پنل').': '.implode('، ', $names);
        }

        $live = $locs->filter(fn ($l) => (bool) $l->sale_enabled)->count();

        return '🧩 لوکیشن‌ها ('.$locs->count()
            .($live === $locs->count() ? '' : ' — '.Num::persian((string) $live).' فروش فعال'.($live === 0 ? ' ⛔️' : ''))
            ."):\n".implode("\n", $groups)."\n";
    }

    /**
     * The customer groups that pay their own typed price for this plan — set from «👥 گروه‌های
     * کاربری ← 💰 قیمت پلن‌ها». Shown here so a seller changing this plan's price can see that some
     * customers will not pay the new number.
     */
    private function groupPricesLine(BotContext $context, Plan $p): string
    {
        $rows = PlanGroupPrice::where('tenant_id', $context->tenant->id)
            ->where('plan_id', $p->id)
            ->with('group')
            ->orderBy('id')
            ->get()
            ->filter(fn (PlanGroupPrice $row) => $row->group !== null);

        if ($rows->isEmpty()) {
            return '';
        }

        return '👥 قیمت گروهی: '.$rows->map(
            fn (PlanGroupPrice $row) => Ui::label((string) $row->group->name, 20).' '.number_format((int) $row->price).' ت'
        )->implode('، ')."\n";
    }

    public function detail(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $p = $context->tenant->plans()->with('category')->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        // A ready product listed here (the plan list shows the whole catalogue) has its own card. The
        // VPN card's editors — category move, delivery text, follow-up — refuse a product by design, so
        // drawing them for one put buttons on screen that answered «این پلن پیدا نشد».
        if ($p->is_manual) {
            app(ManualSaleScreen::class)->detail($context, (int) $p->id);

            return;
        }
        [$pos, $total] = PlanOrder::position($p);
        // Does this shop sell through anybody? The wholesale price is meaningless if not, and a card
        // this long does not need a row that answers a question the seller has never had.
        $hasResellers = Reseller::where('parent_tenant_id', $context->tenant->id)->exists();
        $vol = $p->volumeLabel();
        $badge = $p->badges['prefix'] ?? '—';
        $protos = implode('، ', $p->protocols ?: []) ?: '—';
        $about = PlanLabel::description($p, 200);
        $text = "📦 پلن: {$p->name}\n━━━━━━━━━━━━━━\n"
            .($about !== '' ? "📝 {$about}\n" : "📝 توضیح: — (روی پیش‌فاکتور نمایش داده می‌شود)\n")
            .'📂 دسته: '.($p->category?->name ?? '-')."\n"
            .'📅 مدت: '.$p->durationLabel()."\n📊 حجم: {$vol}".($p->isFairUse() ? ' ♾ (به مشتری «نامحدود» نشان داده می‌شود)' : '')."\n"
            .$this->fairUseNotes($p)
            // The cap the plan is sold with. Said on the card because «۳۰ گیگ» and «۳۰ گیگ تک‌کاربره»
            // are two different products at two different prices, and nothing else on this screen
            // distinguished them.
            .'🔌 اتصال هم‌زمان: '.((int) $p->ip_limit > 0
                ? Num::persian((string) (int) $p->ip_limit).' دستگاه'
                : 'نامحدود')
            // …and whether the servers behind it will actually honour that. A plan reading
            // «۱ دستگاه» on a PasarGuard or Marzban panel is a promise only this database keeps:
            // setIpLimit() is a documented no-op there, so the number was being SOLD as
            // «تک‌کاربره» and enforced nowhere. See DeviceLimit.
            .((int) $p->ip_limit > 0 && ($ignored = $this->panelsIgnoringDeviceLimit($p)) !== []
                ? ' ⚠️ روی '.implode('، ', $ignored).' اعمال نمی‌شود'
                : '')."\n"
            .'💰 قیمت: '.number_format($p->price_retail).' تومان'
                .($p->isMetered() ? ' (هزینهٔ باز کردن سرویس)' : '')."\n"
            // A metered plan's real price is its rate, and the volume line above it says «نامحدود» —
            // true of the panel and misleading on its own, since the wallet is what actually stops it.
            .($p->isMetered()
                ? '💳 صورتحساب: مصرف‌محور · هر گیگ '.number_format($this->meteredRate($context, $p))." تومان\n"
                : '')
            ."🔌 پروتکل‌ها: {$protos}\n"
            .'🔢 جای این پلن در فروشگاه: '.Num::persian((string) $pos).' از '.Num::persian((string) $total)
                .' (در دستهٔ «'.($p->category?->name ?? '—')."»)\n"
            ."🎨 نشان دکمه: {$badge}\n"
            .$this->locationsLine($p)
            .'⏳ شروع زمان: '.($p->start_on_first_use ? 'از اولین اتصال مشتری' : 'از لحظهٔ خرید')."\n"
            .app(PlanResetScreen::class)->cardLine($p)
            .'📦 موجودی: '.$this->stockLine($p)."\n"
            // Only shown to a shop that HAS resellers: on every other shop it is a line of noise on
            // an already-long card, and «پیرو تخفیف نمایندگی» answers a question nobody asked.
            .($hasResellers
                ? '🤝 قیمت نماینده: '.($p->price_reseller === null
                    ? 'پیرو درصد تخفیف هر نماینده'
                    : number_format((int) $p->price_reseller).' تومان (ثابت)')."\n"
                : '')
            .$this->groupPricesLine($context, $p)
            .'وضعیت: '.($p->is_active ? '🟢 فعال' : '🔴 غیرفعال')."\n"
            .'👁 نمایش: '.self::visibilityLabel($p).' — '.(self::VISIBILITY[$p->visibility][2] ?? self::VISIBILITY['public'][2]);
        // The card keeps what a seller changes week to week; everything else is one tap further, on
        // «⚙️ تنظیمات پیشرفته» (advanced()). It was 28 buttons on one screen, and sellers named it
        // when they said the bot was too complicated to find anything in.
        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('💰 قیمت', callback_data: "pset:price:{$p->id}"),
                InlineKeyboardButton::make('✏️ نام', callback_data: "pset:name:{$p->id}"),
                InlineKeyboardButton::make('📊 حجم', callback_data: "pset:gb:{$p->id}"),
                InlineKeyboardButton::make('📅 مدت', callback_data: "pset:dur:{$p->id}"),
            )
            ->addRow(
                InlineKeyboardButton::make('🧩 لوکیشن‌های فروش', callback_data: "planloc:{$p->id}"),
                InlineKeyboardButton::make('📦 موجودی', callback_data: "pset:stock:{$p->id}"),
            )
            ->addRow(InlineKeyboardButton::make(
                ($about !== '' ? '📝 ویرایش توضیح' : '📝 افزودن توضیح'),
                callback_data: "pset:desc:{$p->id}",
            ))
            // The three most-used advanced settings, one tap from the card: the wholesale price (only on
            // a shop that has resellers), the device cap and the customer's-eye preview.
            ->addRow(...array_values(array_filter([
                $hasResellers ? InlineKeyboardButton::make('🤝 قیمت نماینده', callback_data: "pset:rprice:{$p->id}") : null,
                InlineKeyboardButton::make('🔌 اتصال هم‌زمان', callback_data: "pset:iplimit:{$p->id}"),
                InlineKeyboardButton::make('👁 نمایش به مشتری', callback_data: "planpreview:{$p->id}"),
            ])))
            ->addRow(InlineKeyboardButton::make('⚙️ تنظیمات پیشرفته', callback_data: "planadv:{$p->id}"))
            ->addRow(
                InlineKeyboardButton::make($p->is_active ? '⏸ غیرفعال کردن' : '▶️ فعال کردن', callback_data: "plantoggle:{$p->id}"),
                InlineKeyboardButton::make('🗑 حذف', callback_data: "plandelask:{$p->id}", style: Ui::DESTRUCTIVE),
            )
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:plans'));
        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * «⚙️ تنظیمات پیشرفته» of one plan — every setting the card used to carry that a seller does not
     * change every week: protocols, category, info blocks, caps, order and look, start and reset,
     * billing, visibility and the delivery messages.
     */
    /** The `pset:`/`pfield:` fields whose button is on advanced(): their wizard returns there. */
    public const ADVANCED_FIELDS = ['badge', 'pergb'];

    public function advanced(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $p = $context->tenant->plans()->with('category')->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        if ($p->is_manual) {
            app(ManualSaleScreen::class)->detail($context, (int) $p->id);

            return;
        }
        [$pos, $total] = PlanOrder::position($p);
        $hasResellers = Reseller::where('parent_tenant_id', $context->tenant->id)->exists();

        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('🔌 پروتکل‌ها', callback_data: "planproto:{$p->id}"),
                InlineKeyboardButton::make('📂 تغییر دسته', callback_data: "plancatmv:{$p->id}"),
            )
            // «توضیح همهٔ پلن‌های این دسته» — the seller asked for it from the plan, one description at
            // a time being exactly the chore. Only for whoever may use it (CategoryDescriptionScreen
            // is owner-only), so nobody is shown a button that refuses them.
            ->addRow(...array_values(array_filter([
                InlineKeyboardButton::make('🗂 بلوک‌های اطلاعات', callback_data: "ibp:{$p->id}"),
                $p->category_id !== null && $this->guards->owner($context->tenant, $context->telegramId(), 'catalog')->allowed
                    ? InlineKeyboardButton::make('📝 توضیح کل دسته', callback_data: "catdescask:{$p->category_id}")
                    : null,
            ])))
            // The wholesale price sits beside the device cap, and only on a shop that has resellers —
            // `array_filter` because InlineKeyboardMarkup is a plain Telegram type with no `when()`.
            // Arrows, not a number. The number field could not move a plan UP at all: every plan was
            // born at 0, the shop sorts ascending, and the setter clamped negatives away — so the
            // smallest number an admin could send was already the biggest one in the category.
            ->addRow(...array_filter([
                $pos > 1 ? InlineKeyboardButton::make('⬆️ بالاتر', callback_data: "pmove:up:{$p->id}") : null,
                $pos < $total ? InlineKeyboardButton::make('⬇️ پایین‌تر', callback_data: "pmove:down:{$p->id}") : null,
                InlineKeyboardButton::make('🎨 نشان', callback_data: "pset:badge:{$p->id}"),
                // Drawn in the colour it is set to, so the page previews what the shop shows.
                InlineKeyboardButton::make('🖌 رنگ دکمه', callback_data: "pcolor:{$p->id}", style: ButtonColor::ofPlan($p)),
            ]))
            ->addRow(
                InlineKeyboardButton::make(
                    ($p->start_on_first_use ? '⏳' : '🕒').' شروع: '.($p->start_on_first_use ? 'اولین اتصال' : 'خرید'),
                    callback_data: "planhold:{$p->id}",
                ),
                InlineKeyboardButton::make('🔁 ریست حجم', callback_data: "pdreset:{$p->id}"),
            )
            ->addRow(...array_filter([
                InlineKeyboardButton::make(
                    ($p->isMetered() ? '💳 مصرف‌محور' : '🧾 قیمت ثابت'),
                    callback_data: "planbilling:{$p->id}",
                ),
                $p->isMetered() ? InlineKeyboardButton::make('📈 قیمت هر گیگ', callback_data: "pset:pergb:{$p->id}") : null,
            ]))
            ->addRow(InlineKeyboardButton::make(
                '♾ نمایش نامحدود (مصرف منصفانه): '.($p->isFairUse() ? 'روشن' : 'خاموش'),
                callback_data: "planfair:{$p->id}",
            ))
            ->addRow(
                InlineKeyboardButton::make('📋 کپی این پلن', callback_data: "planclone:{$p->id}"),
            )
            ->addRow(
                InlineKeyboardButton::make('📈 تاریخچهٔ قیمت', callback_data: "planprice:{$p->id}"),
                // public → hidden → reseller-only, one tap per step; wears the state it is in.
                InlineKeyboardButton::make(self::visibilityLabel($p), callback_data: "planvis:{$p->id}"),
            )
            ->addRow(
                // ✓ when the plan says its own «سرویس شما فعال شد» instead of the shop's.
                InlineKeyboardButton::make('📨 متن تحویل'.(DeliveryText::ofPlan($p) !== null ? ' ✓' : ''), callback_data: "pdtext:{$p->id}"),
            );
        // «👥 انتخاب تعداد کاربر هنگام خرید» — the invoice chooser, on this plan (UserCount). Only
        // where there is a finite count to start from; «همهٔ پلن‌ها» in its settings outranks it.
        if (! $p->is_manual && (int) ($p->ip_limit ?? 0) > 0) {
            $kb->addRow(InlineKeyboardButton::make(
                '👥 انتخاب تعداد کاربر هنگام خرید: '.(UserCount::openOnPlan($context->tenant, (int) $p->id) ? 'روشن' : 'خاموش'),
                callback_data: "planusers:{$p->id}",
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "aplan:{$p->id}"));

        $context->bot->editMessageText(
            text: "⚙️ تنظیمات پیشرفتهٔ پلن «{$p->name}»\n━━━━━━━━━━━━━━\n"
                ."چیزهایی که کمتر عوض می‌شوند: پروتکل، دسته، سقف دستگاه، ترتیب و ظاهر دکمه، شروع زمان و ریست حجم، شیوهٔ قیمت‌گذاری، نمایش و پیام‌های تحویل.\n"
                .'مقدار فعلی هرکدام روی کارت پلن نوشته شده است.',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * «موجودی» as the seller needs to read it.
     */
    private function stockLine(Plan $plan): string
    {
        $left = PlanStock::remaining($plan);

        return match (true) {
            $left === null => 'نامحدود',
            $left === 0 => '⛔️ ناموجود (فروشش متوقف است)',
            default => Num::persian((string) $left).' عدد'.($plan->is_manual ? ' کانفیگ آماده' : ''),
        };
    }

    /**
     * Flip a plan between a fixed price and per-gigabyte billing.
     *
     * Switching TO metered clears the volume cap, because the two cannot both be the limit: a plan
     * that bills for what is used and also stops at 50 GB would take the customer's money and then
     * cut them off at a number nothing on the screen mentions. The panel is left uncapped and the
     * wallet becomes the ceiling — which is the one a customer can see and top up.
     *
     * Existing services are untouched. They were sold on the terms that were showing at the time,
     * and a seller experimenting with a billing mode must not silently re-price what people already
     * bought; the change applies to the next sale.
     */
    public function toggleBilling(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $plan = $context->tenant->plans()->find($id);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $metered = ! $plan->isMetered();
        $changes = ['billing' => $metered ? 'metered' : 'fixed'];
        $record = ['billing' => $changes['billing']];
        $restored = null;
        if ($metered) {
            $changes['data_limit_gb'] = null;
            // Kept on the audit row so the way back can hand it back. It used to be dropped: a seller
            // who tapped «📊 مصرفی» and straight back left «۲۵ گیگ» saved as UNLIMITED, and every
            // customer who bought it afterwards got an uncapped service.
            $record['gb_before'] = $plan->data_limit_gb !== null ? (float) $plan->data_limit_gb : null;
        } elseif (! ((float) $plan->data_limit_gb > 0)) {
            $restored = $this->volumeBeforeMetered($context, $plan);
            if ($restored !== null) {
                $changes['data_limit_gb'] = $restored;
                $record['gb_restored'] = $restored;
            }
        }
        $plan->update($changes);

        AuditLog::record($context->tenant->id, 'plan.billing', (int) $context->telegramId(), $plan, $record);

        $context->bot->answerCallbackQuery(
            text: match (true) {
                $metered => 'مصرف‌محور شد: هزینه از کیف پول مشتری، به‌ازای هر گیگ.',
                $restored !== null => 'به قیمت ثابت برگشت و حجم قبلی ('.Num::persian(Ui::gb($restored)).' گیگ) سر جایش آمد.',
                default => '⚠️ به قیمت ثابت برگشت، ولی حجم این پلن الان «نامحدود» است. اگر حجم دارد، از «ویرایش حجم» واردش کنید.',
            },
            show_alert: ! $metered && $restored === null,
        );
        $this->advanced($context, $id);
    }

    /** The cap this plan had before its last switch to «مصرفی», from that switch's audit row. */
    private function volumeBeforeMetered(BotContext $context, Plan $plan): ?float
    {
        $row = AuditLog::where('tenant_id', $context->tenant->id)->where('action', 'plan.billing')
            ->where('subject_type', Plan::class)->where('subject_id', $plan->id)
            ->latest('id')->get()
            ->first(fn (AuditLog $r) => ($r->changes['billing'] ?? null) === 'metered');
        $gb = $row?->changes['gb_before'] ?? null;

        return is_numeric($gb) && (float) $gb > 0 ? (float) $gb : null;
    }

    /**
     * What one gigabyte costs on this plan — its own rate, else the shop's.
     *
     * The plan's own servers that will ignore its device cap, by name.
     *
     * Named rather than counted, because the seller's next action is to open THAT panel — and the
     * one-line form on the card has to be short enough to sit after the number.
     *
     * @return list<string>
     */
    private function panelsIgnoringDeviceLimit(Plan $plan): array
    {
        return $plan->locations()->with('panel')->get()
            ->map(fn ($l) => $l->panel)
            ->filter(fn ($panel) => $panel && ! $panel->supportsIpLimit())
            ->unique('id')
            ->map(fn ($panel) => (string) $panel->name)
            ->values()
            ->all();
    }

    private function meteredRate(BotContext $context, Plan $plan): int
    {
        return (int) ($plan->price_per_gb ?: ($this->source($context)->branding['price_per_gb'] ?? 0));
    }

    /** Protocol picker for a plan (vless/vmess/trojan) — toggle each on/off. */
    public function protocols(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $p = $context->tenant->plans()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $current = $p->protocols ?: [];
        $kb = InlineKeyboardMarkup::make();
        foreach (['vless', 'vmess', 'trojan', 'shadowsocks'] as $proto) {
            $on = in_array($proto, $current, true);
            $kb->addRow(InlineKeyboardButton::make(($on ? '✅ ' : '⬜️ ').$proto, callback_data: "planprotot:{$id}:{$proto}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "aplan:{$id}"));
        $context->bot->editMessageText(text: "🔌 پروتکل‌های پلن «{$p->name}»\nبرای روشن/خاموش کردن هر پروتکل روی آن بزنید:", reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function toggleProtocol(BotContext $context, int $id, string $proto): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        if (! in_array($proto, ['vless', 'vmess', 'trojan', 'shadowsocks'], true)) {
            $context->bot->answerCallbackQuery();

            return;
        }
        $p = $context->tenant->plans()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $current = $p->protocols ?: [];
        $next = in_array($proto, $current, true)
            ? array_values(array_diff($current, [$proto]))
            : array_values(array_unique([...$current, $proto]));
        if (empty($next)) {
            $context->bot->answerCallbackQuery(text: 'حداقل یک پروتکل باید فعال بماند.', show_alert: true);

            return;
        }
        $p->update(['protocols' => $next]);
        $this->protocols($context, $id);
    }

    /**
     * Bind a plan to SPECIFIC locations (not all). Only ✅ locations are sold for this plan and
     * provisioned on their own panel — the attachment IS how a plan becomes "per server".
     *
     * Scoped to the plan's OWN servers by default, and that is the whole point of the screen.
     *
     * The add-plan wizard opens by asking «این پلن روی کدام پنل ساخته شود؟» and its confirmation
     * names that server — then this screen, which the confirmation itself links to, used to list
     * every location of every panel in one flat run of look-alike rows. An admin who had just
     * created a plan for one server was shown sixteen rows spanning five servers, several with
     * duplicate names, and reasonably read that as the plan not being bound to anything. It was
     * bound correctly; the screen simply threw away the context the wizard had established.
     *
     * So: group by panel, show the plan's own panels, and put everything else behind a deliberate
     * tap — because attaching a location from a second panel is a real decision (it makes the plan
     * multi-panel), not something to stumble into while scrolling.
     */
    public function locations(BotContext $context, int $id, bool $showAll = false): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $plan = $context->tenant->plans()->find($id);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $locations = $context->tenant->locations()->with('panel')->orderBy('panel_id')->orderBy('sort_order')->orderBy('id')->get();
        if ($locations->isEmpty()) {
            $context->bot->editMessageText(
                text: 'هیچ لوکیشنی تعریف نشده است. ابتدا از بخش «پنل‌ها»، لوکیشن‌های پنل را همگام‌سازی یا یک لوکیشن دستی اضافه کنید.',
                reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "aplan:{$id}")),
            );
            $context->bot->answerCallbackQuery();

            return;
        }
        $attached = $plan->locations()->pluck('locations.id')->all();

        // Grouped by server, in the order the list already comes back (panel_id, then the admin's
        // own sort). A group is "the plan's own" if any of its locations is attached.
        $groups = $locations->groupBy(fn ($l) => (int) ($l->panel_id ?? 0));
        $ownGroups = $groups->filter(
            fn ($rows) => $rows->contains(fn ($l) => in_array($l->id, $attached, true))
        );
        // Nothing attached yet (the panel had no sellable location when the plan was made) → show
        // everything, since there is no "own server" to narrow down to and hiding all of it would
        // leave the admin staring at an empty screen.
        $visible = ($showAll || $ownGroups->isEmpty()) ? $groups : $ownGroups;
        $hidden = $groups->count() - $visible->count();

        $kb = InlineKeyboardMarkup::make();
        foreach ($visible as $panelId => $rows) {
            $panel = $rows->first()->panel;
            $onHere = $rows->filter(fn ($l) => in_array($l->id, $attached, true))->count();

            // A heading, which Telegram has no row type for — so it is a button that just
            // re-renders this same screen in the same view.
            $kb->addRow(InlineKeyboardButton::make(
                '── '.($panel?->name ?? 'بدون پنل').' · '.PanelNodeSyncService::resourceTerm($panel)." ({$onHere}/".$rows->count().') ──',
                callback_data: ($showAll ? 'planlocx:' : 'planloc:').$id,
            ));
            // The warehouse state, on the row. A ✅ on a 🔴/⚫️ location sells nothing — every picker
            // downstream (buy, reseller buy, migration, custom service) and InboundMode::refsFor
            // filter on `sale_enabled` — so the tick alone was never the whole truth, and an admin
            // reading ticks could not see why the sale produced fewer configs than rows they ticked.
            $sellableHere = $rows->filter(fn ($l) => (bool) $l->sale_enabled);
            foreach ($rows as $l) {
                $on = in_array($l->id, $attached, true);
                $state = match (true) {
                    $l->sync_status === 'missing' => ' · ⚫️ در پنل نیست',
                    ! $l->sale_enabled => ' · 🔴 فروش خاموش',
                    default => '',
                };
                // The toggle carries the current view, so unticking the last location of a server
                // does not fold the expanded list up underneath the admin mid-edit.
                $kb->addRow(InlineKeyboardButton::make(
                    ($on ? '✅ ' : '⬜️ ').trim(($l->flag ?? '').' '.$l->name).$state,
                    callback_data: ($showAll ? 'planloctogx:' : 'planloctog:')."{$id}:{$l->id}",
                ));
            }
            if ($rows->count() > 1) {
                // Turning a location 🟢 in the warehouse does NOT tick it on plans that already
                // exist — a plan keeps the ticks it was born with — and nothing on this screen said
                // so, which is how «۵ لوکیشن روشن کردم، پلن ۳ تا دارد» happens. So the bulk button
                // names the gap and its size instead of a generic «همه».
                $gap = $sellableHere->reject(fn ($l) => in_array($l->id, $attached, true));
                $onLabel = match (true) {
                    // Bulk-ticking a 🔴/⚫️ row only adds a tick that builds nothing; a single row
                    // stays tappable for a deliberate pre-tick before the sale is switched on.
                    $gap->isEmpty() => '✅ همه',
                    $onHere > 0 => '➕ افزودن '.Num::persian((string) $gap->count()).' لوکیشن 🟢 جاافتاده',
                    default => '✅ همهٔ 🟢',
                };
                $kb->addRow(
                    InlineKeyboardButton::make($onLabel, callback_data: "planlocbulk:{$id}:{$panelId}:1"),
                    InlineKeyboardButton::make('⬜️ هیچ‌کدام', callback_data: "planlocbulk:{$id}:{$panelId}:0"),
                );
            }
        }

        if (! $showAll && $hidden > 0) {
            $kb->addRow(InlineKeyboardButton::make("➕ نمایش {$hidden} پنل دیگر", callback_data: "planlocx:{$id}"));
        } elseif ($showAll && $ownGroups->isNotEmpty() && $groups->count() > $ownGroups->count()) {
            $kb->addRow(InlineKeyboardButton::make('➖ فقط پنل‌های این پلن', callback_data: "planloc:{$id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "aplan:{$id}"));

        $onTotal = count($attached);
        // Ticks that are ALSO 🟢 in the warehouse — the only ones a sale can use. Reporting the raw
        // tick count as «لوکیشن فعال» is what let «۵ تیک» and «۳ کانفیگ» both be true on one screen.
        $liveTotal = $locations->filter(
            fn ($l) => in_array($l->id, $attached, true) && (bool) $l->sale_enabled
        )->count();
        $panelNames = $ownGroups->map(fn ($rows) => $rows->first()->panel?->name ?? '—')->values()->all();

        // What this plan will actually produce, per panel, in configs — the one number the admin is
        // trying to work out on this screen and the one it never showed. «۵ تیک» and «۱ کانفیگ» are
        // both true at once under the default mode, and reading the ticks alone cannot tell you.
        $outcome = [];
        foreach ($ownGroups as $rows) {
            $panel = $rows->first()->panel;
            if (! $panel) {
                continue;
            }
            $ticked = $rows->filter(fn ($l) => in_array($l->id, $attached, true));
            // Counted on the sellable ticks, not the ticks: `InboundMode::targetsFor` and every buy
            // path narrow the same way, so a tick on a location whose sale is off (or that the last
            // sync marked ⚫️ missing) builds nothing and must not be promised as a config.
            //
            // Both clauses, phrased exactly as the resolver phrases them, so this screen's «۳
            // کانفیگ» and what provisioning actually asks the panel for cannot come apart. `missing`
            // is redundant while the sync forces sale off with it — and it is the redundancy that
            // makes the two definitions identical rather than merely equivalent today.
            $buildable = fn ($l) => (bool) $l->sale_enabled && $l->sync_status !== ServiceTargets::GONE;
            $sellable = $rows->filter($buildable);
            $live = $ticked->filter($buildable);
            $mode = $panel->supportsAllNodes() ? InboundMode::of($panel) : InboundMode::ONE;
            // sort_order then id — the very order the buy screen picks in, so «۱ کانفیگ» names the
            // location the customer actually gets rather than whichever row came back first.
            $names = $live->sortBy([['sort_order', 'asc'], ['id', 'asc']])
                ->map(fn ($l) => (string) $l->name)->values()->all();

            $line = match (true) {
                $ticked->isEmpty() => '🖥 '.$panel->name.' — هیچ لوکیشنی ✅ نیست، پس از این پنل فروشی انجام نمی‌شود.',
                $mode === InboundMode::ALL => '🖥 '.$panel->name.' — 📡 مشتری روی همهٔ لوکیشن‌های 🟢 این پنل ('
                    .Num::persian((string) $sellable->count()).') کانفیگ می‌گیرد؛ ✅‌های این صفحه بی‌اثرند.',
                $live->isEmpty() => '🖥 '.$panel->name.' — ⛔️ هر '.Num::persian((string) $ticked->count())
                    .' تیک این پنل 🔴/⚫️ است، پس هیچ کانفیگی ساخته نمی‌شود.',
                // After the 🔴 check on purpose: a tick still has to be live for the plan to be sold
                // from this panel at all (LocationSelector) — it just no longer decides WHERE.
                $mode === InboundMode::FIXED => '🖥 '.$panel->name.' — 📌 مشتری روی لوکیشن‌های ثابت این پنل ('
                    .implode('، ', InboundMode::fixedNames($panel)).') کانفیگ می‌گیرد؛ ✅‌های این صفحه فقط یعنی «از این پنل فروخته شود».',
                $mode === InboundMode::TEMPLATE => '🖥 '.$panel->name.' — 👤 مشتری مثل کاربر الگوی «'
                    .(InboundMode::template($panel) ?? '—').'» کانفیگ می‌گیرد؛ ✅‌های این صفحه فقط یعنی «از این پنل فروخته شود».',
                $mode === InboundMode::PLAN => '🖥 '.$panel->name.' — 📦 مشتری '.Num::persian((string) $live->count())
                    .' کانفیگ می‌گیرد: '.implode('، ', $names),
                default => '🖥 '.$panel->name.' — 📍 مشتری ۱ کانفیگ می‌گیرد ('.($names[0] ?? '—').')'
                    .($live->count() > 1 ? '؛ '.Num::persian((string) ($live->count() - 1)).' لوکیشن دیگر فقط جایگزینِ هنگام خطا هستند.' : '.'),
            };

            // Under ALL, FIXED and TEMPLATE the ticks do not decide where a service is built, so the
            // «tick these too» advice below would be advice about nothing.
            if (! in_array($mode, [InboundMode::ALL, InboundMode::FIXED, InboundMode::TEMPLATE], true)) {
                $dead = $ticked->count() - $live->count();
                if ($dead > 0 && $live->isNotEmpty()) {
                    $line .= "\n   ↳ ".Num::persian((string) $dead).' تیک دیگر 🔴/⚫️ است و کانفیگی نمی‌سازد.';
                }
                // The gap the admin cannot see from here: locations this server WILL sell that this
                // plan never got ticked on, because ticks are set once at creation and turning a
                // location 🟢 later touches no existing plan.
                $gap = $sellable->reject(fn ($l) => in_array($l->id, $attached, true));
                if ($gap->isNotEmpty()) {
                    $line .= "\n   ↳ ⚠️ ".Num::persian((string) $gap->count()).' لوکیشن 🟢 این پنل تیک نخورده ('
                        .implode('، ', $gap->map(fn ($l) => (string) $l->name)->values()->all())
                        .')؛ برای فروش روی آن‌ها تیکشان بزنید.';
                }
            }
            // A new tick used to reach new sales only; on a panel that can attach, it now reaches the
            // services already sold on this plan as well, and the seller should know it will.
            if ($mode === InboundMode::PLAN && $ticked->isNotEmpty() && PanelServiceSync::locationsSupported($panel)) {
                $line .= "\n   ↳ ".(PanelServiceSync::autoEnabled($panel)
                    ? '🔄 تیک تازه ظرف ۲ دقیقه به سرویس‌های فعلیِ این پلن هم اضافه می‌شود.'
                    : '⏸ تیک تازه فقط برای فروش‌های جدید است (افزودن خودکار به سرویس‌های فعلی در «تنظیمات پیشرفتهٔ پنل» خاموش است).')
                    // Unticking reaches them only where the seller asked for it: it cuts customers
                    // off what they are using.
                    .(PanelServiceSync::autoDetachEnabled($panel)
                        ? "\n   ↳ 🧹 برداشتن تیک هم ظرف ۲ دقیقه آن لوکیشن را از سرویس‌های فعلیِ این پلن برمی‌دارد."
                        : "\n   ↳ برداشتن تیک، سرویس‌های فعلی را از آن لوکیشن برنمی‌دارد؛ برای آن «🧩 لوکیشن‌های سرور ← 🔗 همگام‌سازی سرویس‌ها»، یا خودکارش را در «تنظیمات پیشرفتهٔ پنل» روشن کنید.");
            }
            // A disabled panel is refused by LocationSelector, so ticks on it are moot until it is
            // switched back on — and panelDelete tells the seller «disable it first so sales stop».
            if (($panel->status ?? '') !== 'active') {
                $line .= "\n   ↳ ⛔️ این پنل غیرفعال است؛ تا فعال نشود از آن فروشی انجام نمی‌شود.";
            }

            $outcome[] = $line;
        }

        $context->bot->editMessageText(
            text: "🧩 لوکیشن‌های فروشِ پلن «{$plan->name}»\n━━━━━━━━━━━━━━\n"
                ."این پلن روی کدام لوکیشن‌های سرور فروخته شود. (فهرستِ خودِ سرور در «پنل‌ها ← آن پنل ← 🧩 لوکیشن‌های سرور» است.)\n"
                .match (true) {
                    $onTotal === 0 => "⚠️ هیچ لوکیشنی برای این پلن فعال نیست؛ تا زمانی که یکی را فعال نکنید، خرید این پلن ناموفق می‌شود.\n",
                    $liveTotal === 0 => '⛔️ '.Num::persian((string) $onTotal)." لوکیشن ✅ است ولی هیچ‌کدام فروش فعال (🟢) ندارند؛ خرید این پلن ناموفق می‌شود.\n",
                    $liveTotal < $onTotal => '✅ '.Num::persian((string) $liveTotal).' از '.Num::persian((string) $onTotal)
                        .' لوکیشن ✅ فروش فعال دارد (بقیه 🔴/⚫️) — پنل: '.implode('، ', $panelNames)."\n",
                    default => "✅ {$onTotal} لوکیشن فعال — پنل: ".implode('، ', $panelNames)."\n",
                }
            ."\nفقط لوکیشن‌هایی فروخته می‌شوند که هم ✅ باشند و هم در انبارِ پنل 🟢؛ سرویس روی همان پنل ساخته می‌شود.\n"
            .($outcome === [] ? '' : "\n".implode("\n", $outcome)."\n")
            ."\n📡 «چند کانفیگ» را حالتِ هر پنل تعیین می‌کند، نه تعداد ✅ — از «پنل‌ها ← تنظیمات پیشرفته ← 📡 لوکیشن سرویس».\n"
            .'برای فعال/غیرفعال‌کردن، روی هر لوکیشن بزنید:',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * Turn every location of ONE server on or off for a plan — a 10-inbound panel in one tap.
     *
     * Re-renders expanded after a turn-OFF: that server no longer has an attached location, so the
     * default view would drop it and the admin's own last action would appear to have deleted the
     * group they were looking at.
     */
    public function bulkLocations(BotContext $context, int $id, int $panelId, bool $on): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $plan = $context->tenant->plans()->find($id);
        if (! $plan || ! $context->tenant->panels()->whereKey($panelId)->exists()) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $ids = $context->tenant->locations()->where('panel_id', $panelId)->pluck('id')->all();
        if ($ids && ! $on) {
            $plan->locations()->detach($ids);
            PanelServiceSync::scheduleRemoval($context->tenant->panels()->find($panelId), $context->telegramId());
        } elseif ($ids) {
            // Tick only what the server will actually sell: a ✅ on a 🔴/⚫️ location produces no
            // config (every buy path filters `sale_enabled`), so bulk-ticking them just buries the
            // real ones in ticks that do nothing. Falls back to all of them when the panel has
            // nothing sellable at all, so the button is never a silent no-op.
            $sellable = $context->tenant->locations()
                ->where('panel_id', $panelId)->where('sale_enabled', true)->pluck('id')->all();
            $plan->locations()->syncWithoutDetaching(array_fill_keys($sellable ?: $ids, ['price_delta' => 0]));
            PanelServiceSync::schedule($context->tenant->panels()->find($panelId), $context->telegramId());
        }
        $this->locations($context, $id, showAll: ! $on);
    }

    /** @param  bool  $showAll  re-render the expanded (all-servers) view, per the button tapped */
    public function toggleLocation(BotContext $context, int $id, int $locId, bool $showAll = false): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $plan = $context->tenant->plans()->find($id);
        $loc = $context->tenant->locations()->find($locId);
        if (! $plan || ! $loc) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        if ($plan->locations()->where('locations.id', $locId)->exists()) {
            $plan->locations()->detach($locId);
            // Only where the seller switched it on: an untick takes access away. See PanelServiceSync.
            PanelServiceSync::scheduleRemoval($loc->panel, $context->telegramId());
        } else {
            $plan->locations()->syncWithoutDetaching([$locId => ['price_delta' => 0]]);
            // The plan's services already sold get the new tick too — see PanelServiceSync.
            PanelServiceSync::schedule($loc->panel, $context->telegramId());
        }
        $this->locations($context, $id, showAll: $showAll);
    }

    public function askField(BotContext $context, string $key, int $id): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        // `warranty` was missing from this list while its prompt, its numeric handling and its save
        // arm all existed below — so «🛡 گارانتی تعویض» on a product answered the tap and did
        // nothing, from the day the warranty shipped. The list is the one place a `pset:` key can be
        // forgotten, and forgetting it produces a control that looks live.
        if (! in_array($key, ['price', 'name', 'desc', 'gb', 'dur', 'durh', 'sort', 'badge', 'pergb', 'iplimit', 'stock', 'rprice', 'warranty', 'cap', 'dnote'], true)) {
            $context->bot->answerCallbackQuery();

            return;
        }
        $u = $context->user();
        $u->update(['meta' => array_merge($u->meta ?? [], ['awaiting' => "pfield:{$key}:{$id}"])]);
        $labels = [
            'price' => 'قیمت جدید (تومان) را بفرستید:',
            'name' => 'نام جدید پلن را بفرستید:',
            'desc' => "توضیح این پلن را بفرستید (روی پیش‌فاکتور، پیش از مبلغ، به مشتری نشان داده می‌شود).\nمی‌توانید چند خط بنویسید. برای حذف توضیح «-» بفرستید:",
            'gb' => self::VOLUME_PROMPT_EDIT,
            // A pooled («فروش دستی») product is the one kind that can legitimately have no expiry at
            // all — the config in the pool simply never dies — so zero means something there and is
            // refused everywhere else, where a service born expired is a dead account and a ticket.
            // A closure for the same reason `iplimit` is one: the table is built for every field edit,
            // and this arm costs a query.
            'dur' => fn () => 'مدت جدید (روز) را بفرستید (۰ = بدون انقضا):',
            'durh' => '⏱ مدت جدید را به ساعت بفرستید (مثلاً ۱۲ یا ۳۶):',
            'warranty' => "🛡 گارانتی تعویض این محصول، به روز.\n\n"
                ."تا این تعداد روز پس از خرید، مشتری می‌تواند درخواست تعویض کانفیگ بدهد و شما با یک تپ از انبار جایگزینش می‌کنید.\n"
                .'۰ یعنی گارانتی ندارد و دکمه‌اش به مشتری نشان داده نمی‌شود:',
            'cap' => "📦 سقف فروش روزانهٔ این محصول\n\n"
                ."هر روز حداکثر چند تا از این را می‌توانید تحویل بدهید؟ پس از پر شدن، تا نیمه‌شب دکمهٔ خریدش به مشتری نشان داده نمی‌شود.\n\n"
                ."عدد را بفرستید (۰ = بدون محدودیت).\n"
                .'ℹ️ روز بر اساس تقویم شمسی و ساعت تهران حساب می‌شود.',
            'dnote' => "📝 راهنمای پس از تحویل\n\n"
                ."چه کاری باید با چیزی که تحویل می‌گیرد بکند؟ این متن هم داخل پیام تحویل می‌آید و هم روی کارت سرویسش می‌ماند.\n\n"
                .'متن را بفرستید، یا «-» برای حذف:',
            'sort' => "شمارهٔ ترتیب این پلن را بفرستید (عدد کوچک‌تر بالاتر).\n\n"
                .'ℹ️ برای جابه‌جایی ساده‌تر، از دکمه‌های «⬆️ بالاتر» و «⬇️ پایین‌تر» در صفحهٔ پلن استفاده کنید.',
            'badge' => 'یک ایموجی به‌عنوان نشان دکمه بفرستید (یا «-» برای حذف):',
            // Editable from the bot at last. `plans.stock` has always existed and was reachable only
            // from the web panel — which was tolerable while it did nothing, and a trap now that a
            // plan at zero genuinely stops selling: the seller who runs their shop from Telegram
            // could be sold out with no way to reopen.
            'stock' => "📦 موجودی این پلن\nچند عدد از این پلن برای فروش باقی است؟\n\n"
                ."عدد را بفرستید:\n"
                ."• «-» = بدون محدودیت (پیش‌فرض)\n"
                ."• ۰ = ناموجود؛ فروشش متوقف می‌شود و روی دکمه‌اش «ناموجود» نوشته می‌شود\n\n"
                .'ℹ️ با هر فروش یکی کم می‌شود. وقتی دوباره از صفر بالاتر ببریدش، به همهٔ منتظران خبر داده می‌شود.',
            'pergb' => "قیمت هر گیگابایت را به تومان بفرستید.\n\n"
                .'ℹ️ ۰ بفرستید تا نرخ پیش‌فرض فروشگاه («قیمت‌های پایه») استفاده شود.',
            // `plans.price_reseller` has been read by PricingService since resellers existed and was
            // writable only from the web console — so a seller who runs their shop from Telegram
            // could not set a wholesale price at all, and every reseller bought at
            // retail-minus-their-percent whether that was the intended margin or not.
            'rprice' => "🤝 قیمت این پلن برای نماینده‌ها را به تومان بفرستید.\n\n"
                ."این عدد جای قیمت خرده‌فروشی می‌نشیند و درصد تخفیف نمایندگی روی آن اعمال نمی‌شود.\n"
                ."نماینده‌ای که تخفیف ندارد (۰٪) این پلن را هم با قیمت کامل می‌خرد.\n"
                .'ℹ️ «-» بفرستید تا حذف شود و دوباره «قیمت خرده‌فروشی منهای درصد نماینده» ملاک باشد.',
            // Named servers, not «پنل‌هایی که چنین قابلیتی ندارند»: this plan's own panels are known
            // here, and a seller running PasarGuard could not tell from the old wording whether they
            // were being warned. See DeviceLimit.
            // A closure, so reading this plan's panels costs a query only on the tap that needs it —
            // the table is built for every field edit.
            'iplimit' => fn () => "🔌 حداکثر اتصال هم‌زمان\nهر سرویسِ این پلن هم‌زمان روی چند دستگاه کار کند؟\n\n"
                ."عدد را بفرستید:\n"
                ."• ۰ = بدون محدودیت\n"
                ."• ۱ = تک‌کاربره (فقط یک دستگاه در یک زمان)\n"
                ."• ۲ یا بیشتر = همان تعداد دستگاه هم‌زمان\n\n"
                .(($p = $context->tenant->plans()->find($id)) ? DeviceLimit::hintForPlan($p) : DeviceLimit::hint()),
        ];
        $prompt = $labels[$key] ?? '';
        $prompt = $prompt instanceof \Closure ? $prompt() : $prompt;
        $product = $context->tenant->plans()->whereKey($id)->first();
        // The text being replaced, in view: a description is rewritten, not written from nothing,
        // and it is not otherwise on this screen.
        if ($key === 'desc' && ($current = trim((string) $product?->description)) !== '') {
            $prompt .= "\n\n📄 توضیح فعلی:\n".mb_substr($current, 0, 1500);
        }

        // A panel plan's length can be days or hours, so its prompt carries the other unit as a
        // button. Days stay ARMED, so «۳۰» typed straight away still means thirty days. A pooled
        // product keeps its days-only prompt: its expiry is the item's own, counted in dates.
        if (in_array($key, ['dur', 'durh'], true) && ($plan = $context->tenant->plans()->where('is_manual', false)->find($id))) {
            $context->bot->editMessageText(
                text: $prompt."\n\nالان: ".$plan->durationLabel(),
                reply_markup: InlineKeyboardMarkup::make()
                    ->addRow(
                        $key === 'dur'
                            ? InlineKeyboardButton::make('⏱ به ساعت می‌دهم', callback_data: "pdurunit:h:{$id}")
                            : InlineKeyboardButton::make('📅 به روز می‌دهم', callback_data: "pdurunit:d:{$id}"),
                        InlineKeyboardButton::make('♾ بدون انقضا', callback_data: "pdurunit:n:{$id}"),
                    )
                    ->addRow(InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel')),
            );
            $context->bot->answerCallbackQuery();

            return;
        }

        $context->bot->editMessageText(
            text: $prompt,
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * «⏱ به ساعت» / «📅 به روز» under the duration prompt — the same field in the other unit — or
     * «♾ بدون انقضا», which saves the zero length the days field already reads as «never expires».
     */
    public function durationUnit(BotContext $context, string $unit, int $id): void
    {
        if ($unit === 'n') {
            $context->bot->answerCallbackQuery();
            // The prompt this button sits under armed `pfield:dur:{id}`; the button answers it, so
            // it is disarmed here as a typed answer would be — left armed, the seller's next message
            // anywhere in the bot became this plan's new length.
            $this->wizard->disarm($context->user());
            $this->saveField($context, $context->user()->fresh() ?? $context->user(), "dur:{$id}", '0');

            return;
        }
        $this->askField($context, $unit === 'h' ? 'durh' : 'dur', $id);
    }

    public function saveField(BotContext $context, BotUser $admin, string $payload, string $value): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'catalog')) {
            return;
        }
        [$key, $id] = array_pad(explode(':', $payload, 2), 2, null);
        $plan = $context->tenant->plans()->find((int) $id);
        if (! $plan) {
            // The value they just typed has nowhere to go, so this is the end of the flow — give them
            // the list to go back to rather than a message with no way out of it.
            $context->bot->sendMessage(
                text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.',
                reply_markup: $this->backTo('admin:plans'),
            );

            return;
        }

        $value = trim($value);
        // `stock` is numeric too, but «-» is a real answer there — «no ceiling» — so it cannot go
        // through a filter whose job is to reject everything that is not a digit.
        // `gb` is read below as a DECIMAL, not through this digit filter, which would turn «0.5» into 5.
        if ($key === 'gb') {
            $gb = Plan::parseVolume($value);
            if ($gb === null) {
                $this->wizard->arm($admin, "pfield:{$payload}");
                $context->bot->sendMessage(text: self::VOLUME_INVALID, reply_markup: $this->cancelRow(false));

                return;
            }
            $value = (string) $gb;
        }
        // A length is a whole number of days or hours; «۱٫۵» through the digit filter below is 15.
        if (in_array($key, ['dur', 'durh'], true) && Num::hasFraction($value)) {
            $this->wizard->arm($admin, "pfield:{$payload}");
            $context->bot->sendMessage(
                text: '❌ عدد صحیح بفرستید'.($key === 'dur' ? ' — برای کسر روز، مدت را «⏱ به ساعت» بدهید (مثلاً ۳۶):' : ' (مثلاً ۱۲):'),
                reply_markup: $this->cancelRow(false),
            );

            return;
        }
        // Zero hours is not a length. The create wizard refuses it; this edit floored it to ONE hour
        // without a word, so a stray «۰» turned a month-long plan into an hour-long one. «-12» is
        // refused for the same reason rather than read as twelve.
        if ($key === 'durh' && (Num::wholeOrNull($value) ?? 0) < 1) {
            $this->wizard->arm($admin, "pfield:{$payload}");
            $context->bot->sendMessage(text: '❌ تعداد ساعت را با رقم بفرستید — دست‌کم ۱ ساعت (مثلاً ۱۲):', reply_markup: $this->cancelRow(false));

            return;
        }
        $numeric = in_array($key, ['price', 'dur', 'durh', 'sort', 'pergb', 'iplimit'], true)
            || (in_array($key, ['stock', 'rprice'], true) && $value !== '-');
        $numeric = $numeric || in_array($key, ['warranty', 'cap'], true);
        if ($numeric) {
            $value = (string) preg_replace('/\D+/', '', Num::normalize($value));
            if ($value === '') {
                $this->wizard->arm($admin, "pfield:{$payload}");
                $context->bot->sendMessage(text: '❌ این یک عدد نیست. فقط رقم بفرستید:', reply_markup: $this->cancelRow(false));

                return;
            }
        }
        // Asked again rather than clamped: «۳۰۰» devices is a typo, not a wish for 255.
        if ($key === 'iplimit' && (strlen(ltrim($value, '0')) > 3 || (int) $value > self::MAX_IP_LIMIT)) {
            $this->wizard->arm($admin, "pfield:{$payload}");
            $context->bot->sendMessage(text: '❌ حداکثر '.Num::persian((string) self::MAX_IP_LIMIT).' دستگاه. عدد را دوباره بفرستید (۰ = بدون محدودیت):', reply_markup: $this->cancelRow(false));

            return;
        }

        // Recorded before the write, because after it the old number is gone. Only the retail price
        // and only when it MOVED: a seller who opens the field, looks at it and sends the same number
        // has not changed a price, and a history full of those is a history nobody reads.
        //
        // Into AuditLog rather than a table of its own: the trail already exists, is already
        // tenant-scoped, and «📜 رویدادها» already reads it — a `plan_price_changes` table would be a
        // second record of the same event that the events feed could not see.
        if ($key === 'price' && (int) $value !== (int) $plan->price_retail) {
            AuditLog::record($context->tenant->id, 'plan.price_changed', (int) $context->bot->userId(), $plan, [
                'from' => (int) $plan->price_retail,
                'to' => max(0, (int) $value),
            ]);
        }

        match ($key) {
            // Typing a price is choosing a TOMAN price: a figure typed here on a product whose price
            // is written in dollars would be overwritten by the next rate fetch, so the dollar
            // denomination steps aside. See Support\ForeignPrice.
            'price' => $plan->update([
                'price_retail' => max(0, (int) $value),
                'price_currency' => ForeignPrice::TOMAN, 'price_foreign' => null,
            ]),
            'name' => $plan->update(['name' => Ui::label($value)]),
            // Prose, so it keeps its line breaks and is only cleared by an explicit «-».
            'desc' => $plan->update(['description' => self::typedDescription($value)]),
            'gb' => $plan->update(['data_limit_gb' => (float) $value > 0 ? (float) $value : null]),
            // Floored at one day for a panel plan (see the prompt), and at zero for a pooled one,
            // where zero is «no expiry» and provisionManual writes no `expires_at` for it. Capped at
            // ten years because `plans.duration_days` is an unsigned SMALLINT: a fat-fingered
            // «۳۶۵۰۰۰» is out of range for the column, and MySQL answers that with an exception the
            // webhook has nowhere to put — the admin sees the update fail with no reason given.
            // Days replace the whole length, so any hours the plan carried go with them.
            // ۰ = «بدون انقضا» on every plan. A panel plan was floored at one day, on the reasoning
            // that an account born expired is dead — but a zero length is not «expires now», it is
            // «never expires»: provisioning builds it with no date and renewal leaves the date alone.
            'dur' => $plan->update(['duration_days' => min(Plan::MAX_DAYS, max(0, (int) $value)), 'duration_hours' => null]),
            // Hours are split into days + 0–23 hours (Plan::splitHours), floored at one hour and
            // capped at the same ten years the day field is.
            'durh' => $plan->update(array_combine(
                ['duration_days', 'duration_hours'],
                Plan::splitHours(min(Plan::MAX_DAYS * 24, max(1, (int) $value))),
            )),
            // Capped at a year: `plans.warranty_days` is an unsigned SMALLINT, and a warranty longer
            // than the stock's own life is a promise the pool cannot keep.
            'warranty' => $plan->update(['warranty_days' => min(365, max(0, (int) $value))]),
            // 0 is «no ceiling», which is what every product means by never having been asked. Capped
            // at the column's SMALLINT, like every other number on this screen.
            'cap' => $plan->update(['daily_cap' => min(65535, max(0, (int) $value))]),
            'dnote' => $plan->update(['delivery_note' => $value === '-' ? null : mb_substr($value, 0, 600)]),
            'sort' => $plan->update(['sort_order' => min(self::MAX_SORT, max(0, (int) $value))]),
            'pergb' => $plan->update(['price_per_gb' => (int) $value > 0 ? (int) $value : null]),
            // «۳۰ گیگ، تک‌کاربره» — the cap the plan is SOLD with, so it is stamped on every account
            // provisioned from it (ProvisioningService already reads `plan->ip_limit`). 0 is stored
            // as 0 rather than null, because on the x-ui family 0 IS «unlimited» and the two must
            // not be a different thing to the panel than they are to the seller.
            'iplimit' => $plan->update(['ip_limit' => max(0, (int) $value)]),
            'badge' => $plan->update(['badges' => array_merge($plan->badges ?? [], ['prefix' => $value === '-' ? null : mb_substr($value, 0, 4)])]),
            // null is «unlimited», which is what every plan has always been.
            'stock' => $plan->update(['stock' => $value === '-' ? null : max(0, (int) $value)]),
            // null restores «retail minus the reseller's own percent»; a number overrides it, and
            // PricingService then charges no percent on top (see its `price_reseller !== null` arm).
            // A reseller with no discount at all pays retail here too (PricingService::wholesale).
            'rprice' => $plan->update(['price_reseller' => $value === '-' ? null : max(0, (int) $value)]),
            default => null,
        };

        // An hourly length on a plan sold through Hiddify: the panel will round it up to whole days.
        if ($key === 'durh' && ! $plan->fresh()->isWholeDays()
            && $plan->locations()->whereHas('panel', fn ($q) => $q->whereIn('type', array_values(array_filter(PanelType::all(), [PanelType::class, 'wholeDaysOnly']))))->exists()) {
            $context->bot->sendMessage(text: self::HIDDIFY_HOURS_NOTE);
        }

        // A manual product's home is «فروش دستی», not the panel-plan screen — `aplan:` there draws a
        // location picker for a product that lives on no node, which is a dead end the seller has to
        // navigate out of.
        $context->bot->sendMessage(
            text: '✅ '.($plan->is_manual ? 'محصول' : 'پلن').' به‌روزرسانی شد.',
            // A product's settings live on two screens now; the one most of these fields sit on —
            // name, warranty, deadline, cap, guide, duration — is «⚙️ تنظیمات بیشتر».
            reply_markup: $plan->is_manual
                ? InlineKeyboardMarkup::make()->addRow(
                    InlineKeyboardButton::make('🔙 بازگشت', callback_data: "manualp:{$plan->id}"),
                    InlineKeyboardButton::make('⚙️ تنظیمات بیشتر', callback_data: "manualmore:{$plan->id}"),
                )
                : InlineKeyboardMarkup::make()->addRow(in_array($key, self::ADVANCED_FIELDS, true)
                    ? InlineKeyboardButton::make('🔙 بازگشت', callback_data: "planadv:{$plan->id}")
                    : InlineKeyboardButton::make('🔙 بازگشت', callback_data: "aplan:{$plan->id}")),
        );
    }

    /**
     * Move a plan one place up or down in its category.
     *
     * Redraws the plan rather than the list, because the position line is on the plan and an admin
     * nudging it twice should see it move twice without navigating.
     */
    public function moveSort(BotContext $context, string $direction, int $id): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $plan = $context->tenant->plans()->find($id);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        if (! in_array($direction, ['up', 'down'], true)) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $moved = PlanOrder::move($plan, $direction);
        AuditLog::record($context->tenant->id, 'plan.reordered', (int) $context->bot->userId(), $plan, [
            'direction' => $direction, 'moved' => $moved,
        ]);

        // A stale keyboard can ask to move the first plan up; that is not an error, it is a no-op.
        $context->bot->answerCallbackQuery(text: $moved ? 'جابه‌جا شد' : 'همین‌جا اول/آخر است');
        $this->advanced($context, $id);
    }

    /**
     * Who a plan is offered to: [icon, label, what it means].
     *
     * Hidden means «not on any buy list» — the bot's, the mini app's, the storefront's — while every
     * service already sold on it still renews on it (a renewal runs the service's own plan and never
     * asks its visibility). A plan-less service choosing a plan to renew on is a fresh choice, so it
     * is offered public plans only, like a purchase.
     */
    public const VISIBILITY = [
        'public' => ['🌐', 'عمومی', 'در لیست خرید همه دیده می‌شود'],
        'hidden' => ['🙈', 'مخفی', 'در هیچ لیست خریدی نیست؛ سرویس‌های فروخته‌شده همچنان با همین پلن تمدید می‌شوند'],
        'reseller_only' => ['🤝', 'فقط نماینده', 'فقط نمایندگان فعال در لیست خرید می‌بینند'],
    ];

    private static function visibilityLabel(Plan $p): string
    {
        [$icon, $label] = self::VISIBILITY[$p->visibility] ?? self::VISIBILITY['public'];

        return "{$icon} نمایش: {$label}";
    }

    /** «👁 نمایش» — public → hidden → reseller-only → public. */
    public function cycleVisibility(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $p = $context->tenant->plans()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $order = array_keys(self::VISIBILITY);
        $at = array_search((string) $p->visibility, $order, true);
        $next = $order[($at === false ? -1 : $at) + 1] ?? $order[0];
        $from = (string) $p->visibility;
        $p->update(['visibility' => $next]);
        AuditLog::record($context->tenant->id, 'plan.visibility', (int) $context->bot->userId(), $p, ['from' => $from, 'to' => $next]);

        $context->bot->answerCallbackQuery(text: self::VISIBILITY[$next][1].': '.self::VISIBILITY[$next][2]);
        $this->advanced($context, $id);
    }

    public function toggle(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        if ($p = $context->tenant->plans()->find($id)) {
            $p->update(['is_active' => ! $p->is_active]);
            $context->bot->answerCallbackQuery(text: $p->is_active ? 'فعال شد ✅' : 'غیرفعال شد');
            // A product's own screen tapped this, and it goes back there. It used to land on the VPN
            // plan editor — protocols, locations «⚠️ این پلن قابل فروش نیست», connection limits —
            // with «🔙 لیست پلن‌ها» as the only way out: a seller pausing a Spotify listing was
            // dropped into a screen about servers.
            if ($p->is_manual) {
                app(ManualSaleScreen::class)->detail($context, $id);

                return;
            }
            $this->detail($context, $id);
        } else {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }
    }

    /**
     * Toggle «شروع پس از اولین استفاده» for a plan.
     *
     * Guarded by what the plan's own nodes can actually do. Only the panel witnesses a first
     * connection, so a panel that cannot hold an account cannot honour this plan — and finding that
     * out at provision time means a customer has already paid for a service that will be mistimed.
     * Refusing here, while the seller is still editing the catalog, is the only place it is cheap.
     *
     * Existing services are untouched: the flag is copied onto an account when it is provisioned, so
     * turning it on today does not retime what is already out in the field.
     */
    public function toggleHold(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $p = $context->tenant->plans()->with('locations.panel')->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        if (! $p->start_on_first_use) {
            if ($blocker = $this->panelThatCannotHold($p)) {
                $context->bot->answerCallbackQuery(
                    text: "پنل «{$blocker}» نمی‌تواند شروع سرویس را تا اولین اتصال نگه دارد.\n\nیا لوکیشن‌های این پلن را عوض کنید، یا این پلن را روی پنل دیگری بفروشید.",
                    show_alert: true,
                );

                return;
            }
        }

        $p->update(['start_on_first_use' => ! $p->start_on_first_use]);
        AuditLog::record($context->tenant->id, 'plans.start_on_first_use', (int) $context->bot->userId(), $p, [
            'enabled' => (bool) $p->start_on_first_use,
        ]);

        $context->bot->answerCallbackQuery(text: $p->start_on_first_use
            ? 'زمان سرویس از اولین اتصال شروع می‌شود ⏳'
            : 'زمان سرویس از لحظهٔ خرید شروع می‌شود 🕒');
        $this->advanced($context, $id);
    }

    /** `planusers:{id}` — the invoice's user-count chooser on this one plan (UserCount). */
    public function toggleUsers(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $p = $context->tenant->plans()->find($id);
        if (! $p || $p->is_manual || (int) ($p->ip_limit ?? 0) < 1) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد یا «حداکثر اتصال هم‌زمان» محدودی ندارد.', show_alert: true);

            return;
        }
        if (UserCount::settings($context->tenant)['buy']) {
            $context->bot->answerCallbackQuery(text: '«روی فاکتور همهٔ پلن‌ها» روشن است؛ برای تنظیم پلن‌به‌پلن، اول آن را در «👥 تعداد کاربر هنگام خرید» خاموش کنید.', show_alert: true);

            return;
        }
        $on = UserCount::togglePlan($context->tenant, (int) $p->id);
        AuditLog::record($context->tenant->id, 'user_count.plan_toggled', (int) $context->bot->userId(), $p, ['enabled' => $on]);
        $context->bot->answerCallbackQuery(text: $on ? 'مشتری روی فاکتور این پلن تعداد کاربر را انتخاب می‌کند ✅' : 'خاموش شد');
        $this->advanced($context, $id);
    }

    /**
     * «♾ نمایش نامحدود (مصرف منصفانه)» — sell this plan as unlimited while the panel keeps its cap.
     *
     * Only what the CUSTOMER reads changes (button, invoice, mini-app, «سرویس‌های من»); the plan's
     * `data_limit_gb` is still what the panel is given, so the cap is enforced there. A plan with no
     * cap, or sold by the gigabyte, has nothing to hide and is refused.
     */
    public function toggleFairUse(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $p = $context->tenant->plans()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        // Turning it OFF is always allowed - a plan that stopped qualifying (cap removed, made metered,
        // turned into a product) must never be stuck on. Only turning it ON is refused, and the
        // card shows «روشن» only while the flag really applies (isFairUse), so there is no state
        // the admin cannot get out of.
        $turnOn = ! $p->isFairUse();
        if ($turnOn && ! $p->canBeFairUse()) {
            if ($p->fair_use) {
                $p->update(['fair_use' => false]); // a stale flag that no longer applies
            }
            $context->bot->answerCallbackQuery(
                text: 'این پلن سقف حجم ندارد، مصرف‌محور است یا کانفیگ آماده است؛ چیزی برای مخفی کردن نیست.',
                show_alert: true,
            );
            $this->advanced($context, $id);

            return;
        }

        $p->update(['fair_use' => $turnOn]);
        AuditLog::record($context->tenant->id, 'plans.fair_use', (int) $context->bot->userId(), $p, [
            'enabled' => $turnOn,
        ]);

        $context->bot->answerCallbackQuery(text: $turnOn
            ? '♾ به مشتری «نامحدود» نشان داده می‌شود؛ سقف واقعی روی پنل می‌ماند'
            : 'حجم واقعی به مشتری نشان داده می‌شود');
        $this->advanced($context, $id);
    }

    /**
     * The lines under «📊 حجم» about «♾ نمایش نامحدود»: the hint that the panel's own subscription
     * header is out of the bot's hands, and — when the switch is on — the warning that a name saying
     * «۱۰۰ گیگ» gives the cap away on every button regardless.
     */
    private function fairUseNotes(Plan $p): string
    {
        if (! $p->canBeFairUse()) {
            return '';
        }
        $out = "ℹ️ اپ‌های V2Ray حجم را از هدر اشتراک خود پنل می‌خوانند و ممکن است سقف واقعی را نشان دهند؛ ربات نمی‌تواند آن را پنهان کند.\n";
        if ($p->isFairUse() && ! PlanLabel::volumeIsNews((string) $p->name, (float) $p->data_limit_gb)) {
            $out .= "⚠️ نام پلن حجم را نشان می‌دهد؛ برای نمایش نامحدود، نام را عوض کنید.\n";
        }

        return $out;
    }

    /** The name of the first node's panel that cannot hold a service, or null if all of them can. */
    private function panelThatCannotHold(Plan $plan): ?string
    {
        foreach ($plan->locations as $location) {
            $panel = $location->panel;
            if (! $panel) {
                continue;
            }
            try {
                $adapter = app(PanelAdapterFactory::class)->make($panel);
                // A WGPanel that has just shown it ignores «on hold» (not yet upgraded) would sell this
                // plan with its clock running from purchase: the order is never refused over it, so the
                // editor is where the seller is told.
                if (! $adapter->supportsDelayedStart() || ($adapter instanceof WgPanelAdapter && $adapter->knownWithoutHold())) {
                    return (string) $panel->name;
                }
            } catch (Throwable) {
                // An adapter we cannot even build is not evidence either way; the provisioning
                // guard will catch it, and blocking a catalog edit on it would be a worse guess.
                continue;
            }
        }

        return null;
    }

    /**
     * Copy a plan, its locations and all its numbers, then ask only for the new price.
     *
     * A price ladder is the normal shape of a catalog — 50/100/200 GB at three prices, on the same
     * locations, with the same duration and protocols — and building the second and third rung meant
     * walking all seven wizard steps again and re-ticking the same inbounds, with the locations the
     * easiest thing to get subtly wrong.
     *
     * The copy is created INACTIVE on purpose: an exact duplicate appearing in the shop the instant
     * it is made, at the price of the plan it was copied from, is worse than one extra tap. The
     * price prompt comes first because it is the field that always differs.
     */
    /**
     * «🔴 غیرفعال‌کردن همهٔ پلن‌ها» — the outage switch the catalogue did not have.
     *
     * A seller whose only server has gone down needs selling to stop in one tap, not in thirty. The
     * alternative they actually used was switching the whole `sales` feature off, which also closes
     * renewals, top-ups and the wallet — every customer who was NOT affected by the outage loses the
     * bot too.
     *
     * Confirmed, and it says how many it is about to touch: «همهٔ پلن‌ها» on a shop with three plans
     * and on a shop with ninety are different decisions.
     */
    public function bulkToggle(BotContext $context, string $mode): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        if (! in_array($mode, ['on', 'off'], true)) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $on = $mode === 'on';
        $count = $context->tenant->plans()->where('is_active', ! $on)->count();

        if ($count === 0) {
            $context->bot->answerCallbackQuery(
                text: $on ? 'همهٔ پلن‌ها از قبل فعال‌اند.' : 'همهٔ پلن‌ها از قبل غیرفعال‌اند.',
                show_alert: true,
            );

            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen($on ? '🟢 فعال‌کردن همهٔ پلن‌ها' : '🔴 غیرفعال‌کردن همهٔ پلن‌ها',
                Ui::field('📦', 'تعداد', Num::persian((string) $count).' پلن'),
                '',
                $on
                    ? 'همهٔ پلن‌های غیرفعال به منوی خرید برمی‌گردند.'
                    : 'هیچ پلنی در منوی خرید دیده نمی‌شود. سرویس‌های فروخته‌شده دست‌نخورده می‌مانند و تمدید بسته نمی‌شود.',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(
                    InlineKeyboardButton::make('✅ بله', callback_data: "planbulkok:{$mode}", style: $on ? Ui::CONFIRM : Ui::DESTRUCTIVE),
                    InlineKeyboardButton::make('❌ انصراف', callback_data: 'admin:plans'),
                ),
        );
        $context->bot->answerCallbackQuery();
    }

    public function bulkToggleApply(BotContext $context, string $mode): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        if (! in_array($mode, ['on', 'off'], true)) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $on = $mode === 'on';
        $ids = $context->tenant->plans()->where('is_active', ! $on)->pluck('id')->all();
        $context->tenant->plans()->whereIn('id', $ids)->update(['is_active' => $on]);

        // Which plans were flipped, not just how many: turning them all on afterwards would
        // otherwise also switch on the ones the seller had deliberately retired.
        AuditLog::record($context->tenant->id, 'plans.bulk_toggle', (int) $context->bot->userId(), $context->tenant, [
            'to' => $on ? 'active' : 'inactive', 'plans' => $ids,
        ]);

        $context->bot->answerCallbackQuery(text: $on ? 'فعال شد ✅' : 'غیرفعال شد');
        $this->index($context);
    }

    /**
     * «👁 نمایش به مشتری» — this plan, drawn by the screen a customer actually sees.
     *
     * A seller sets a price, a badge, a description and a device cap, and then has no way to look at
     * the result short of opening their own bot from a second Telegram account — which is what they
     * do, and why «چرا اسمش اینجا بریده شده؟» arrives days later.
     *
     * Deliberately BuyScreen's own renderer rather than a mock-up of it: a preview drawn by separate
     * code is a preview that drifts, and the first time it drifts is the first time somebody trusts
     * it. It renders as a message to the admin, so the catalogue screen they came from is still
     * there underneath when they tap back.
     */
    public function preview(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $plan = $context->tenant->plans()->with('category')->find($id);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $context->bot->answerCallbackQuery();
        $context->bot->sendMessage(
            text: Ui::screen('👁 نمایش این پلن به مشتری',
                // Called exactly as BuyScreen calls it, `hold: true` included — that flag is what
                // adds the «⏳» a delayed-start plan wears in the buy menu, and a preview missing it
                // is a preview that disagrees with the screen it previews on the one plan where it
                // matters most.
                Ui::field('🔘', 'روی دکمهٔ خرید', PlanLabel::button($plan, hold: true)),
                Ui::field('📄', 'روی پیش‌فاکتور', PlanLabel::description($plan, 200) ?: '— (توضیحی ثبت نشده)'),
                '',
                // The two states a seller cannot see from the editor, and both of them mean the plan
                // is invisible no matter how well it is written.
                ! $plan->is_active
                    ? '🔴 این پلن غیرفعال است و در منوی خرید دیده نمی‌شود.'
                    : ($plan->locations()->count() === 0
                        ? '⚠️ به هیچ لوکیشنی وصل نیست، پس در منوی خرید دیده نمی‌شود.'
                        : ($plan->category && ! $plan->category->is_visible
                            ? '⚠️ دستهٔ «'.$plan->category->name.'» مخفی است، پس این پلن به مشتری نشان داده نمی‌شود.'
                            : '🟢 مشتری این پلن را در منوی خرید می‌بیند.')),
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "aplan:{$plan->id}")),
        );
    }

    /**
     * «📈 تاریخچهٔ قیمت» — what this plan used to cost, and who changed it.
     *
     * The question a seller asks when a customer says «قبلاً ارزان‌تر بود» and when they are trying to
     * remember what a discount was measured against. Nothing anywhere could answer it: a price edit
     * simply overwrote the column, and the only trace of a BULK change was one row naming the whole
     * catalogue.
     *
     * Built from two kinds of record, because there are two ways a price moves:
     *
     *   `plan.price_changed`  one plan, edited by hand — subject is the plan
     *   `plans.bulk_price`    every plan at once — subject is the TENANT, and each plan's old price
     *                         is in `changes.before[id]`
     *
     * Reading both is what makes the history complete. Reading only the first would quietly omit the
     * change that moved the most money, which is the one somebody is usually asking about.
     */
    public function priceHistory(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $plan = $context->tenant->plans()->find($id);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $rows = AuditLog::where('tenant_id', $context->tenant->id)
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('action', 'plan.price_changed')
                    ->where('subject_type', Plan::class)->where('subject_id', $plan->id))
                ->orWhereIn('action', ['plans.bulk_price', 'plans.gb_price']))
            ->latest('id')->limit(40)->get();

        $actors = BotUser::where('tenant_id', $context->tenant->id)
            ->whereIn('telegram_id', $rows->pluck('actor_id')->filter()->unique()->all())
            ->get()->keyBy('telegram_id');

        $lines = [];
        foreach ($rows as $row) {
            [$from, $to] = $this->priceMove($row, $plan);
            if ($from === null) {
                continue;   // a bulk change from before this plan existed
            }
            // A bulk row holds a «before» for every plan in its scope, including the ones it could not
            // move: a free plan stays at zero, one already at the floor stays there. «🔻 ۰ ← ۰ (گروهی)»
            // is a change that never happened.
            if ($from === $to) {
                continue;
            }

            $who = trim((string) ($actors->get((int) $row->actor_id)?->first_name ?? '')) ?: 'سیستم';
            $arrow = $to > $from ? '🔺' : '🔻';
            $lines[] = $arrow.' '.Ui::toman($from).' ← '.Ui::toman($to)
                .match ($row->action) {
                    'plans.bulk_price' => ' (گروهی)',
                    'plans.gb_price' => ' (گروهی، هر گیگ)',
                    default => '',
                };
            $lines[] = '   👤 '.$who.' · 🗓 '.Jalali::dateTime($row->created_at);

            if (count($lines) >= 24) {
                break;
            }
        }

        if ($lines === []) {
            $lines[] = 'از زمانی که این قابلیت اضافه شد، قیمت این پلن تغییر نکرده است.';
        }

        array_unshift($lines,
            Ui::field('📦', 'پلن', Ui::label((string) $plan->name, 40)),
            Ui::field('💰', 'قیمت فعلی', Ui::toman((int) $plan->price_retail)),
            '',
        );

        $context->bot->editMessageText(
            text: Ui::screen('📈 تاریخچهٔ قیمت', ...$lines),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('💰 تغییر قیمت', callback_data: "pset:price:{$plan->id}"))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "aplan:{$plan->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * The before/after this row holds FOR THIS PLAN, or [null, null] when it holds none.
     *
     * A bulk row carries every plan's old price and the operation that was applied, so this plan's
     * «after» is that operation applied to its own «before» — recomputing it here rather than storing
     * a row per plan, which would have made one catalogue-wide change into thirty audit entries.
     *
     * @return array{0:int|null, 1:int}
     */
    private function priceMove(AuditLog $row, Plan $plan): array
    {
        if ($row->action === 'plan.price_changed') {
            return [(int) ($row->changes['from'] ?? 0), (int) ($row->changes['to'] ?? 0)];
        }

        $before = $row->changes['before'][$plan->id] ?? null;
        if ($before === null) {
            return [null, 0];
        }
        // A per-gigabyte reprice has no single operation to replay — every plan got its own figure,
        // so the row keeps the «after» beside the «before» (GbPriceScreen::apply).
        if ($row->action === 'plans.gb_price') {
            return [(int) $before, (int) ($row->changes['after'][$plan->id] ?? $before)];
        }

        // The bulk screen's own arithmetic, so the history shows what was applied rather than a
        // second implementation of it that agrees today and drifts on the next edit.
        $adjust = BulkPriceScreen::adjuster((string) ($row->changes['op'] ?? ''), (int) ($row->changes['value'] ?? 0));

        return [(int) $before, $adjust((int) $before)];
    }

    public function clone(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $plan = $context->tenant->plans()->find($id);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $copy = $plan->replicate(['created_at', 'updated_at']);
        $copy->name = Ui::clip($plan->name.' (کپی)', 60);
        $copy->is_active = false;
        $copy->save();

        // Carry the per-location price deltas too: a copy that kept the locations but dropped their
        // surcharges would sell the same nodes at quietly different prices.
        $pivot = [];
        foreach ($plan->locations()->get() as $loc) {
            $pivot[$loc->id] = ['price_delta' => $loc->pivot->price_delta ?? 0];
        }
        if ($pivot !== []) {
            $copy->locations()->syncWithoutDetaching($pivot);
        }

        // …and its info blocks («❓ سؤال متداول», «⚠️ هشدار», …). They live in their own table, so
        // replicate() above leaves them behind: every column of the plan came across — delivery
        // text, reset cycle, colour — and the FAQ the seller wrote for it silently did not.
        foreach ($plan->infoBlocks()->get() as $block) {
            $block->replicate(['created_at', 'updated_at'])->fill(['plan_id' => $copy->id])->save();
        }

        $admin = $context->user();
        $this->wizard->arm($admin, "pfield:price:{$copy->id}");
        $context->bot->answerCallbackQuery(text: 'کپی شد ✅');
        $context->bot->editMessageText(
            text: "📋 کپی پلن «{$plan->name}» ساخته شد\n━━━━━━━━━━━━━━\n"
                .'🧩 لوکیشن‌ها: '.count($pivot)." (همان لوکیشن‌های پلن اصلی)\n"
                .'📊 حجم: '.$copy->volumeLabel()
                .' · 📅 مدت: '.$copy->durationLabel()."\n"
                ."🔴 فعلاً غیرفعال است تا تنظیمش را تمام کنید.\n\n"
                .'💰 قیمت پلن جدید را به تومان بفرستید:',
            reply_markup: $this->stepKeyboard($admin),
        );
    }

    public function confirmDelete(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $plan = $context->tenant->plans()->find($id);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.');

            return;
        }
        // What deleting actually costs, instead of a bare «قابل بازگشت نیست».
        //
        // `orders.plan_id` is nullOnDelete, so the money history survives — but the plan is what
        // renewal prices and sizes a service from, so every live service sold on this plan loses its
        // renew path the moment it goes. Turning the plan OFF removes it from the shop and keeps all
        // of that working, which is what an admin clearing out their catalog almost always means.
        $sold = Order::where('tenant_id', $context->tenant->id)->where('plan_id', $id)->count();
        $live = Account::where('tenant_id', $context->tenant->id)
            ->where('status', 'active')
            ->whereHas('order', fn ($q) => $q->where('plan_id', $id))
            ->count();

        $refundable = $this->refundableOrders($context, $id)->count();

        // Codes fenced to this plan. They stop matching anything once it is gone and are switched
        // off — said here so the seller is not surprised by a campaign code that went quiet.
        $codes = DiscountCode::where('tenant_id', $context->tenant->id)->where('plan_id', $id)->where('is_active', true)->count();

        $kb = InlineKeyboardMarkup::make();
        if ($plan->is_active) {
            $kb->addRow(InlineKeyboardButton::make('🔴 فقط غیرفعال کن (پیشنهادی)', callback_data: "plantoggle:{$id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "plandel:{$id}", style: Ui::DESTRUCTIVE));
        // Only offered when there is money to hand back: a plan nobody bought has nothing to refund,
        // and drawing the button anyway invites an admin to look for a step that does nothing.
        if ($refundable > 0) {
            $kb->addRow(InlineKeyboardButton::make(
                '♻️ حذف + بازگشت وجه به '.Num::persian((string) $refundable).' مشتری',
                callback_data: "plandelrefundask:{$id}",
                style: Ui::DESTRUCTIVE,
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "aplan:{$id}"));

        $context->bot->editMessageText(
            text: "⚠️ حذف پلن «{$plan->name}»؟\n━━━━━━━━━━━━━━\n"
                .($sold > 0
                    ? "🧾 {$sold} سفارش با این پلن ثبت شده ({$live} سرویس فعال).\n"
                        ."سابقهٔ مالی سفارش‌ها حفظ می‌شود، اما تمدید این سرویس‌ها دیگر ممکن نخواهد بود.\n\n"
                    : "این پلن هنوز فروشی نداشته است.\n\n")
                .($refundable > 0
                    ? '♻️ گزینهٔ «حذف + بازگشت وجه»: سرویس‌ها از پنل حذف و مبلغ هر سفارش به همان روشی که پرداخت شده '
                        ."برگردانده می‌شود (کیف پول یا اعتبار نمایندگی) و به مشتری اطلاع داده می‌شود.\n\n"
                    : '')
                .($codes > 0
                    ? '🎟 '.Num::persian((string) $codes).' کد تخفیفِ مخصوص این پلن غیرفعال می‌شود '
                        ."(روی محصول دیگری اعمال نمی‌شود).\n\n"
                    : '')
                .'اگر فقط می‌خواهید از فروشگاه حذف شود، «غیرفعال کردن» کافی است و همه‌چیز سالم می‌ماند.',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        // A MODEL delete, not a query-builder one: Plan's `deleting` hook is what switches off the
        // discount codes scoped to this plan, and a builder delete skips model events entirely.
        if ($plan = $context->tenant->plans()->find($id)) {
            Plan::deletingAs($context->telegramId(), fn () => $plan->delete());
        }
        $context->bot->answerCallbackQuery(text: 'حذف شد 🗑');
        $this->index($context);
    }

    /**
     * The orders a «حذف + بازگشت وجه» would actually pay back.
     *
     * Paid or active, not already refunded, and not free — a trial or a family child costs nothing, so
     * «refunding» it would delete a customer's service and hand them zero, which reads as the shop
     * confiscating a gift. They are left to the plain delete.
     */
    private function refundableOrders(BotContext $context, int $planId)
    {
        return Order::where('tenant_id', $context->tenant->id)
            ->where('plan_id', $planId)
            ->whereIn('status', ['paid', 'active'])
            ->where('amount', '>', 0)
            ->whereNull('meta->refunded');
    }

    /**
     * Second confirmation, with the total, because this is the one delete that MOVES MONEY.
     *
     * The first screen asks about the catalogue; this one asks about the shop's balance. An admin
     * clearing out old products should not be able to refund a month of sales with one mis-tap, so
     * the amount is spelled out and the button says what it will cost.
     */
    public function confirmDeleteWithRefund(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $plan = $context->tenant->plans()->find($id);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.');

            return;
        }

        $orders = $this->refundableOrders($context, $id);
        $count = $orders->count();
        $total = (int) $orders->sum('amount');

        if ($count === 0) {
            $context->bot->answerCallbackQuery(text: 'سفارش قابل بازپرداختی برای این پلن نیست.', show_alert: true);
            $this->confirmDelete($context, $id);

            return;
        }

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(
                '✅ بله، '.Ui::toman($total).' برگردان',
                callback_data: "plandelrefund:{$id}",
                style: Ui::DESTRUCTIVE,
            ))
            ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "aplan:{$id}"));

        $context->bot->editMessageText(
            text: Ui::screen(
                '♻️ حذف پلن با بازگشت وجه',
                Ui::field('📦', 'پلن', $plan->name),
                Ui::field('👥', 'تعداد سفارش', Num::persian((string) $count)),
                Ui::field('💰', 'مجموع بازپرداخت', Ui::toman($total)),
                '',
                'با تأیید:',
                '۱) سرویس هر سفارش از پنل و از ربات حذف می‌شود؛',
                '۲) مبلغ به همان روشی که پرداخت شده برمی‌گردد (کیف پول یا اعتبار نمایندگی)؛',
                '۳) به هر مشتری پیام اطلاع‌رسانی می‌رود؛',
                '۴) در پایان، خود پلن حذف می‌شود.',
                '',
                '⚠️ این کار قابل بازگشت نیست.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * Refund every buyer, then delete the plan.
     *
     * Sequential and in-process rather than queued, deliberately: the operator is standing in front
     * of the result and a queued job would leave them looking at a plan that is still there. The
     * plan is deleted LAST — if a refund throws, the plan survives and the run can be repeated,
     * because RefundService's claim makes an already-refunded order a no-op rather than a double
     * payment.
     */
    public function deleteWithRefund(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $plan = $context->tenant->plans()->find($id);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.');

            return;
        }

        $context->bot->answerCallbackQuery(text: 'در حال بازپرداخت...');

        $refunds = 0;
        $total = 0;
        $failed = 0;
        // Every service the panel did not settle as asked — refused, unreachable, or not the bot's
        // to delete — so the summary can say which ones to look at by hand. See RefundService.
        $problems = [];

        foreach ($this->refundableOrders($context, $id)->with('botUser')->get() as $order) {
            try {
                $outcome = app(RefundService::class)->refund($order, deleteService: true, actorTelegramId: (int) $context->bot->userId());
            } catch (Throwable $e) {
                report($e);
                $failed++;

                continue;
            }

            if ($outcome === null) {
                continue;
            }

            $refunds++;
            $total += $outcome['amount'];
            array_push($problems, ...$outcome['panel_problems']);

            $dest = $outcome['to_credit'] ? 'اعتبار نمایندگی شما' : 'کیف پول شما';
            // What happened to THIS order's service — a renewal or an order never built has none to
            // delete, and «سرویس شما حذف شد» was said to those customers too.
            BotHandlers::tellUserFrom(
                $context->bot,
                $order->botUser,
                '♻️ مبلغ '.number_format($outcome['amount']).' تومان بابت سفارش '.$order->tracking_number
                    ." به {$dest} بازگردانده شد".RefundService::customerServiceNote($outcome).'.'
                    .RefundService::clawbackNote($outcome)
                    ."\n\nاین محصول از فروشگاه حذف شده است؛ برای انتخاب سرویس جدید از منوی خرید استفاده کنید.",
            );
        }
        $panelNotes = RefundService::operatorNotes($problems);

        $name = $plan->name;

        // A refund that threw leaves the plan in place, as the docblock promises: `orders.plan_id` is
        // nullOnDelete, so deleting it now would strand the unpaid order where no repeat can find it.
        if ($failed > 0) {
            AuditLog::record($context->tenant->id, 'plan.refunds_partial', (int) $context->bot->userId(), $plan, [
                'refunds' => $refunds, 'total' => $total, 'failed' => $failed,
            ]);
            $context->bot->editMessageText(
                text: Ui::screen(
                    '⚠️ بازپرداخت ناقص ماند',
                    Ui::field('📦', 'پلن', $name),
                    Ui::field('👥', 'بازپرداخت‌شده', Num::persian((string) $refunds).' سفارش'),
                    Ui::field('💰', 'مجموع', Ui::toman($total)),
                    '',
                    '❌ '.Num::persian((string) $failed).' سفارش بازپرداخت نشد، پس پلن حذف نشد.',
                    'دوباره «حذف + بازگشت وجه» را بزنید؛ سفارش‌های بازپرداخت‌شده دوباره پرداخت نمی‌شوند.',
                ).$panelNotes,
                reply_markup: InlineKeyboardMarkup::make()
                    ->addRow(InlineKeyboardButton::make('♻️ تلاش دوباره', callback_data: "plandelrefundask:{$id}"))
                    ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "aplan:{$id}")),
            );

            return;
        }

        Plan::deletingAs($context->telegramId(), fn () => $plan->delete());   // model delete — fires the hook that retires its scoped discount codes

        AuditLog::record($context->tenant->id, 'plan.deleted_with_refunds', (int) $context->bot->userId(), $plan, [
            'refunds' => $refunds, 'total' => $total, 'failed' => $failed,
        ]);

        $context->bot->editMessageText(
            text: Ui::screen(
                '♻️ انجام شد',
                Ui::field('📦', 'پلن حذف‌شده', $name),
                Ui::field('👥', 'بازپرداخت‌شده', Num::persian((string) $refunds).' سفارش'),
                Ui::field('💰', 'مجموع', Ui::toman($total)),
            ).$panelNotes,
            reply_markup: InlineKeyboardMarkup::make()->addRow(AdminNav::sectionBack($context->tenant, 'admin:vpn')),
        );
    }
}
