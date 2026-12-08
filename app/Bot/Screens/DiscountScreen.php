<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Support\AdminNav;
use App\Support\CopyButton;
use App\Support\DiscountCodeAdmin;
use App\Support\GlobalDiscount;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\OrderKind;
use App\Support\Pager;
use App\Support\PlanLabel;
use App\Support\PriceFloor;
use App\Support\PromoCode;
use App\Support\ResellerDiscountCodes;
use App\Support\Switches;
use App\Support\TransferRules;
use App\Support\Ui;
use App\Support\When;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Codes a customer types at checkout — as distinct from a campaign, which announces itself.
 *
 * A code has a value, a ceiling on uses, and a scope: everything, one plan, some servers, or one
 * customer group. The scope is what makes «20% off» safe to hand out, because a code with no scope is
 * a code somebody will post publicly and every plan in the shop will be sold at a discount by morning.
 *
 * ── Product OR server, because a promotion is usually about a server ────────────────────────
 *
 * «به جای محصول، پنل رو بزار. یعنی بشه یه پنل کامل با همه محصولاتش انتخابش کرد. یا دو پنل. همه
 * پنل ها.» `plan_id` picks exactly one plan, so a seller filling a new server had to mint one code
 * per plan on it and mint another every time they added a plan. The panel scope is a LIST for the
 * same reason the request said «یا دو پنل», and it is a tick list rather than a single choice
 * because that is the only shape that can say «these two and not the third».
 *
 * The two scopes are independent and both must pass: a code for one plan ON one server is a real
 * thing to want, and neither field is the other's replacement.
 *
 * ── Usage is reserved when the code is APPLIED, not when payment lands ──────────────────────
 *
 * A code limited to 100 uses will otherwise go to several hundred people: they all apply it, all sit
 * on unpaid invoices, and the counter only moves as payments confirm. Reserving at apply-time and
 * releasing on cancellation is what makes the ceiling mean something, and it is a decision worth
 * stating because the obvious implementation is the wrong one.
 */
class DiscountScreen extends BotScreen
{
    /** The seller's own list's filters: what each shows, as its button reads. */
    public const FILTERS = ['all' => 'همه', 'on' => 'فعال', 'off' => 'غیرفعال', 'spent' => 'منقضی'];

    /**
     * «🎟 مدیریت کدهای تخفیف» — the codes the shop made itself, and nothing else.
     *
     * The list used to hold every code the bot minted for one customer too — a wheel prize, a
     * referral gift — newest first, so a seller's own three codes sat on page 156 under machine-made
     * ones: «چطور کد تخفیف رو غیرفعال یا حذف کنم؟». Those live in «🤖 کدهای خودکار ربات» now.
     */
    public function index(BotContext $context, int $page = 0, string $filter = 'all'): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $filter = isset(self::FILTERS[$filter]) ? $filter : 'all';
        $tenantId = $context->tenant->id;
        $own = fn () => DiscountCode::where('tenant_id', $tenantId)->madeByShop();
        $counts = [
            'all' => $own()->count(),
            'on' => $own()->usable()->count(),
            'off' => $own()->where('is_active', false)->count(),
            'spent' => $own()->spent()->count(),
        ];
        $base = match ($filter) {
            'on' => $own()->usable(),
            'off' => $own()->where('is_active', false),
            'spent' => $own()->spent(),
            default => $own(),
        };
        $total = $counts[$filter];
        $page = Pager::clamp($page, $total);
        $codes = $base->latest('id')->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();
        $ceiling = PriceFloor::maxDiscountPercent($context->tenant);
        $botCodes = DiscountCode::where('tenant_id', $tenantId)->madeByBot()->usable()->count();

        $kb = InlineKeyboardMarkup::make();
        // Both are read from the owner shop (OfferCode::source) and written to this tenant, so on a
        // reseller's sub-bot they would report a success that changes nothing — they inherit instead.
        if (! $context->tenant->isReseller()) {
            $kb->addRow(Switches::button($context->tenant, DiscountCode::ENTRY_SWITCH, 'ورود کد تخفیف توسط مشتری'))
                // The sale that needs no code: one percent off every product, optionally until a time.
                ->addRow(InlineKeyboardButton::make($this->globalLabel($context->tenant), callback_data: 'discglobal'));
        }
        $kb->addRow(InlineKeyboardButton::make('➕ ساخت کد جدید', callback_data: 'discnew'))
            // Above the list, because it governs every row below it. A shop only notices it is
            // missing after a code has already sold something at a price nobody meant to offer.
            ->addRow(InlineKeyboardButton::make(
                '🛡 سقف تخفیف: '.($ceiling >= 100 ? 'بدون سقف' : Num::persian((string) $ceiling).'٪'),
                callback_data: 'discceiling',
            ));
        if ($counts['all'] > 0) {
            $kb->addRow(...array_map(
                fn (string $key, string $label) => InlineKeyboardButton::make(
                    ($key === $filter ? '• ' : '').$label.' '.Num::persian((string) $counts[$key]),
                    callback_data: "discf:{$key}:0",
                ),
                array_keys(self::FILTERS), self::FILTERS,
            ));
            $kb->addRow(InlineKeyboardButton::make('🔎 جستجوی کد', callback_data: 'discfind'));
        }
        foreach ($codes as $d) {
            $kb->addRow(InlineKeyboardButton::make($this->row($d), callback_data: "disc:{$d->id}"));
        }
        Pager::addNav($kb, $total, $page, fn (int $pg) => $filter === 'all' ? "discpage:{$pg}" : "discf:{$filter}:{$pg}");
        $kb->addRow(InlineKeyboardButton::make('🤖 کدهای خودکار ربات'.($botCodes > 0 ? ' · '.Num::persian((string) $botCodes).' فعال' : ''), callback_data: 'discauto'));
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:growth'));

        $lines = ['🎟 مدیریت کدهای تخفیف', '━━━━━━━━━━━━━━'];
        if ($counts['all'] === 0) {
            $lines[] = 'هنوز کدی نساخته‌اید. با «➕ ساخت کد جدید» یک کد بسازید؛ مثلاً OFF20 با ۲۰٪ تخفیف، سقف استفاده و تاریخ انقضا.';
        } else {
            $lines[] = 'کدهایی که خودتان ساخته‌اید: '.Num::persian((string) $counts['all'])
                .' · فعال '.Num::persian((string) $counts['on']).' · غیرفعال '.Num::persian((string) $counts['off'])
                .' · منقضی '.Num::persian((string) $counts['spent']);
            if ($filter !== 'all') {
                $lines[] = 'فیلتر: '.self::FILTERS[$filter].($total === 0 ? ' — کدی با این وضعیت نیست.' : '');
            }
            $lines[] = '📄 '.Pager::label($total, $page);
        }
        $lines[] = $ceiling >= 100
            ? '🛡 سقف تخفیف تنظیم نشده — یک کد مبلغی بزرگ‌تر از قیمت پلن، فاکتور را صفر می‌کند.'
            : '🛡 هیچ کدی بیش از '.Num::persian((string) $ceiling).'٪ قیمت اصلی را کم نمی‌کند.';
        // Inside a reseller's own bot, the parent shop may have switched codes off for it
        // (ResellerDiscountCodes::SUB). The list still works — saying so here is what keeps
        // the reseller from building codes that no customer can use, and wondering why.
        if (! ResellerDiscountCodes::subBotAllows($context->tenant)) {
            $lines[] = '⛔ فروشگاه اصلی کد تخفیف را در این ربات خاموش کرده است؛ کدهای این فهرست فعلاً روی هیچ فاکتوری اعمال نمی‌شوند.';
        }
        $lines[] = 'کدهایی که ربات خودش برای مشتری‌ها می‌سازد (برگشت مشتری، گردونه، دعوت و …) جدا در «🤖 کدهای خودکار ربات» هستند.';
        if ($counts['all'] > 0) {
            $lines[] = 'برای غیرفعال کردن یا حذف، روی کد بزنید.';
        }
        $context->bot->editMessageText(text: implode("\n", $lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** One compact list row: state, code, value, uses, and the expiry while it is still ahead. */
    private function row(DiscountCode $d): string
    {
        // An expired code — or an exhausted one, or one whose start date has not arrived — is
        // still `is_active`, so it drew a green dot while refusing every order that used it.
        // These are the states this list could not say out loud; see state().
        [$mark] = $this->state($d);
        $val = $d->type === 'percent' ? "{$d->value}٪" : number_format($d->value).' ت';

        return "{$mark} {$d->code} · {$val} · {$d->used_count}/".($d->max_uses ?? '∞')
            .($d->expires_at && ! $this->hasExpired($d) ? ' · ⏳ '.Jalali::date($d->expires_at) : '');
    }

    // ── «🔎 جستجوی کد» ─────────────────────────────────────────────────────────────────────────
    //
    // A seller rarely remembers the whole code: «اون کد بیست‌درصدی ماه پیش». So any part of the code
    // matches, in any case, and a number alone also finds the codes worth that much — 20 finds 20٪ and
    // ۲۰٬۰۰۰ تومان alike. The bot's own codes and campaigns are searched too, each marked, so a code a
    // customer sent in a screenshot is found whoever made it.

    private const SEARCH_LIMIT = 20;

    public function search(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $this->ask($context, $context->user(), 'discfind',
            "🔎 جستجوی کد تخفیف\n━━━━━━━━━━━━━━\nهر بخشی از کد را که یادتان هست بفرستید (مثلاً OFF یا 20).\nیک عدد تنها، کدهایی با همان مقدار تخفیف را هم پیدا می‌کند.", edit: true);
    }

    public function saveSearch(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'marketing')) {
            return;
        }
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => null])]);
        $q = strtoupper(trim(Num::normalize($text)));
        $q = (string) preg_replace('/[^A-Z0-9_\-٪%]/u', '', $q);
        $number = preg_replace('/[^0-9]/', '', str_replace(',', '', $q));
        $needle = trim(str_replace(['٪', '%'], '', $q));
        $kb = InlineKeyboardMarkup::make();
        if ($needle === '') {
            $this->reask($context, $admin, 'discfind', '❌ چیزی برای جستجو نماند. بخشی از کد یا یک عدد بفرستید:');

            return;
        }
        $matches = DiscountCode::where('tenant_id', $context->tenant->id)
            ->whereNull('archived_at')
            ->where(function ($w) use ($needle, $number) {
                $w->whereRaw('UPPER(code) LIKE ?', ['%'.$needle.'%']);
                if ($number !== '' && $number === $needle) {
                    $w->orWhere('value', (int) $number);
                }
            })
            ->orderByRaw('CASE WHEN auto_source IS NULL THEN 0 ELSE 1 END')
            ->latest('id')
            ->limit(self::SEARCH_LIMIT + 1)
            ->get();
        $more = $matches->count() > self::SEARCH_LIMIT;
        foreach ($matches->take(self::SEARCH_LIMIT) as $d) {
            $tag = $d->auto_source ? '🤖 ' : '';
            $kb->addRow(InlineKeyboardButton::make($tag.$this->row($d), callback_data: "disc:{$d->id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔎 جستجوی دوباره', callback_data: 'discfind'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:discounts'));
        $lines = ['🔎 نتیجهٔ جستجو برای «'.$needle.'»', '━━━━━━━━━━━━━━'];
        $lines[] = $matches->isEmpty()
            ? 'کدی پیدا نشد. بخش کوتاه‌تری از کد را امتحان کنید.'
            : Num::persian((string) min($matches->count(), self::SEARCH_LIMIT)).' کد پیدا شد'.($more ? ' — بیشتر از این هم هست؛ دقیق‌تر بنویسید.' : '.');
        if ($matches->contains(fn ($d) => $d->auto_source)) {
            $lines[] = '🤖 = ساختهٔ خود ربات';
        }
        $context->bot->sendMessage(text: implode("\n", $lines), reply_markup: $kb);
    }

    // ── «🤖 کدهای خودکار ربات» ─────────────────────────────────────────────────────────────────
    //
    // The codes the bot mints on its own, one per customer — kept, so a support question about one is
    // still answerable, but out of the seller's way: grouped by what made them, with only the ones a
    // customer can still use listed, and a way to clear out the dead ones.

    public function autoIndex(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $tenantId = $context->tenant->id;
        $bot = fn () => DiscountCode::where('tenant_id', $tenantId)->madeByBot();
        $usable = $bot()->usable()->selectRaw('auto_source, COUNT(*) AS n')->groupBy('auto_source')->pluck('n', 'auto_source');
        $all = $bot()->selectRaw('auto_source, COUNT(*) AS n')->groupBy('auto_source')->pluck('n', 'auto_source');
        $dead = $this->deadBotCodes($tenantId)->count();

        $kb = InlineKeyboardMarkup::make();
        $lines = ['🤖 کدهای خودکار ربات', '━━━━━━━━━━━━━━',
            'این کدها را خود ربات برای یک مشتری می‌سازد و برایش می‌فرستد؛ هر کدام یک‌بار مصرف و فقط مال همان مشتری است.', ''];
        if ($all->isEmpty()) {
            $lines[] = 'ربات هنوز کدی نساخته است.';
        }
        foreach (DiscountCode::AUTO_SOURCES as $source => $label) {
            if (! isset($all[$source])) {
                continue;
            }
            $live = (int) ($usable[$source] ?? 0);
            $lines[] = $label.': '.Num::persian((string) $live).' فعال از '.Num::persian((string) $all[$source]);
            $kb->addRow(InlineKeyboardButton::make($label.' · '.Num::persian((string) $live).' فعال', callback_data: "discautol:{$source}:0"));
        }
        if ($dead > 0) {
            $lines[] = '';
            $lines[] = '🧹 '.Num::persian((string) $dead).' کد خودکار منقضی، مصرف‌شده یا خاموش است و فقط فهرست را شلوغ می‌کند.';
            $kb->addRow(InlineKeyboardButton::make('🧹 پاک‌سازی کدهای خودکار بی‌استفاده · '.Num::persian((string) $dead), callback_data: 'disccleanask'));
        }
        $kb->addRow(InlineKeyboardButton::make('🔎 جستجوی کد', callback_data: 'discfind'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:discounts'));
        $context->bot->editMessageText(text: implode("\n", $lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** One automation's codes a customer can still use, newest first. */
    public function autoList(BotContext $context, string $source, int $page = 0): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        if (! isset(DiscountCode::AUTO_SOURCES[$source])) {
            $this->autoIndex($context);

            return;
        }
        $base = DiscountCode::where('tenant_id', $context->tenant->id)->madeByBot()->where('auto_source', $source)->usable();
        $total = (clone $base)->count();
        $page = Pager::clamp($page, $total);
        $kb = InlineKeyboardMarkup::make();
        foreach ($base->latest('id')->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get() as $d) {
            $kb->addRow(InlineKeyboardButton::make($this->row($d), callback_data: "disc:{$d->id}"));
        }
        Pager::addNav($kb, $total, $page, fn (int $pg) => "discautol:{$source}:{$pg}");
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'discauto'));
        $context->bot->editMessageText(
            text: DiscountCode::AUTO_SOURCES[$source]."\n━━━━━━━━━━━━━━\n"
                .($total === 0 ? 'کد فعالی از این نوع نیست؛ همه منقضی یا مصرف شده‌اند.' : 'کدهایی که مشتری هنوز می‌تواند استفاده کند · 📄 '.Pager::label($total, $page)),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** The bot's codes no customer can use any more: switched off, expired, or used up. */
    private function deadBotCodes(int $tenantId)
    {
        return DiscountCodeAdmin::deadBotCodes($tenantId);
    }

    public function confirmCleanup(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $dead = $this->deadBotCodes($context->tenant->id)->count();
        $context->bot->editMessageText(
            text: "🧹 پاک‌سازی کدهای خودکار\n━━━━━━━━━━━━━━\n"
                .Num::persian((string) $dead)." کد خودکار منقضی، مصرف‌شده یا خاموش از فهرست‌ها برداشته می‌شود.\n"
                ."کدی که هرگز استفاده نشده پاک می‌شود؛ کدی که روی سفارشی خورده بایگانی می‌شود تا سابقهٔ خرید و سقف استفادهٔ مشتری دست نخورد.\n"
                .'کدهای فعال و کدهای خودتان دست نمی‌خورند.',
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ پاک‌سازی شود', callback_data: 'discclean'))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'discauto')),
        );
        $context->bot->answerCallbackQuery();
    }

    public function cleanup(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        ['deleted' => $deleted, 'archived' => $archived] = DiscountCodeAdmin::cleanup($context->tenant);
        AuditLog::record($context->tenant->id, 'discount.cleanup', (int) $context->user()->telegram_id, $context->tenant, ['deleted' => $deleted, 'archived' => $archived]);
        $context->bot->answerCallbackQuery(text: '🧹 '.Num::persian((string) $deleted).' پاک شد · '.Num::persian((string) $archived).' بایگانی شد', show_alert: true);
        $this->autoIndex($context);
    }

    public function create(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['disc_wizard' => []])]);
        $this->ask(
            $context, $admin->fresh() ?? $admin, 'disccode', "🎟 ساخت کد تخفیف\n━━━━━━━━━━━━━━\nکد تخفیف را بفرستید (مثال: OFF20) — یا یک کد تصادفی بسازید:", 1, 5, edit: true);
    }

    /**
     * «🎲 کد تصادفی»: a code nobody has to invent, unique in this shop, easy to read aloud — no 0/O
     * or 1/I to confuse a customer typing it from a screenshot. Then the wizard goes on exactly as
     * if the admin had typed it.
     */
    public function randomCode(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        if (($admin->meta['awaiting'] ?? null) !== 'disccode') {
            $context->bot->answerCallbackQuery(text: 'این مرحله تمام شده است.', show_alert: true);

            return;
        }
        $context->bot->answerCallbackQuery();
        $this->saveCode($context, $admin, self::freshCode($context->tenant));
    }

    /** An 8-character code, «OFF» and five unambiguous letters/digits, not yet used in the shop. */
    public static function freshCode(Tenant $tenant): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $code = 'OFF';
            for ($i = 0; $i < 5; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (PromoCode::clash(DiscountCode::where('tenant_id', $tenant->id), $code));

        return $code;
    }

    /**
     * Step 1 — the code itself, canonicalised and checked against the codes the shop already has.
     *
     * publish() writes with `updateOrCreate`, so a code the shop already owns was not a new code at
     * all: it silently replaced the live one's value and caps, kept its `used_count` and its scope,
     * and reported «✅ ساخته شد». A seller re-using a word they had forgotten about rewrote a code
     * that was already in a channel. Refused here instead, with a way to open the one that exists —
     * which is what the sale campaign has always done with the same column.
     */
    public function saveCode(BotContext $context, BotUser $admin, string $code): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'marketing')) {
            return;
        }

        $code = PromoCode::canonical($code);
        if ($code === null) {
            $this->reask($context, $admin, 'disccode',
                '❌ کد نامعتبر است. فقط حروف انگلیسی، عدد، «_» و «-» — دست‌کم دو نویسه. دوباره بفرستید:');

            return;
        }

        $existing = PromoCode::clash(DiscountCode::where('tenant_id', $context->tenant->id), $code);
        if ($existing) {
            $this->reask($context, $admin, 'disccode',
                "❌ کد «{$code}» از قبل وجود دارد"
                    .($existing->archived_at ? ' (بایگانی‌شده)' : '')
                    .".\n"
                    .'یک کد دیگر بفرستید — یا برای تغییر همان کد، از فهرست کدها بازش کنید.');

            return;
        }

        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => null, 'disc_wizard' => ['code' => $code]])]);
        $kb = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make('٪ درصدی', callback_data: 'disctype:percent'),
            InlineKeyboardButton::make('💵 مبلغ ثابت', callback_data: 'disctype:fixed'),
        )->addRow(
            InlineKeyboardButton::make('◀️ مرحله قبل', callback_data: 'wizback'),
            InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel'),
        );
        $context->bot->sendMessage(text: "🎟 ساخت کد تخفیف (۲ از ۵)\nکد: {$code}\n\nنوع تخفیف را انتخاب کنید:", reply_markup: $kb);
    }

    public function pickType(BotContext $context, string $type): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        if (! in_array($type, ['percent', 'fixed'], true)) {
            $context->bot->answerCallbackQuery();

            return;
        }
        $admin = $context->user();
        $wizard = array_merge($admin->meta['disc_wizard'] ?? [], ['type' => $type]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => 'discvalue', 'disc_wizard' => $wizard])]);
        $prompt = $type === 'percent' ? 'درصد تخفیف را بفرستید (مثال: 20):' : 'مبلغ تخفیف (تومان) را بفرستید:';
        $context->bot->editMessageText(text: "🎟 ساخت کد تخفیف (۳ از ۵)\n{$prompt}", reply_markup: $this->cancelRow(false));
        $context->bot->answerCallbackQuery();
    }

    public function saveValue(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'marketing')) {
            return;
        }
        // A whole number, as typed — Persian digits and «۵۰٬۰۰۰» included. Stripping every non-digit
        // read «۵۰ هزار» as a fifty-toman discount, «-20» as 20 and «12.5» as 125, and «0» made a
        // fixed code worth nothing that still spent a use.
        $isPercent = ($admin->meta['disc_wizard']['type'] ?? 'percent') === 'percent';
        $val = Num::whole($value);
        if ($val === null || (! $isPercent && ($val < 1 || $val > PromoCode::MAX_TOMAN))) {
            $this->reask($context, $admin, 'discvalue', $isPercent
                ? '❌ درصد تخفیف را با رقم و بدون اعشار بفرستید (۱ تا ۱۰۰):'
                : '❌ مبلغ تخفیف را به تومان و با رقم بفرستید — بیشتر از صفر، مثلاً 50000:');

            return;
        }
        // A percentage over 100 is REFUSED, not clamped. `min(100, $val)` turned a seller who typed
        // «200» meaning 20 into a shop giving everything away — announced as «✅ کد تخفیف (100٪)
        // ساخته شد», which reads like confirmation rather than a correction. The sale campaign refuses
        // the same value; these two write to one table and must agree about what is in it.
        if (($admin->meta['disc_wizard']['type'] ?? 'percent') === 'percent' && ($val < 1 || $val > 100)) {
            $this->wizard->arm($admin, 'discvalue');
            $context->bot->sendMessage(
                text: '❌ درصد تخفیف باید بین ۱ و ۱۰۰ باشد. دوباره بفرستید:',
                reply_markup: $this->stepKeyboard($admin),
            );

            return;
        }
        $wizard = array_merge($admin->meta['disc_wizard'] ?? [], ['value' => $val]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['disc_wizard' => $wizard])]);
        $this->ask(
            $context, $admin->fresh() ?? $admin, 'discmaxuses', "🎟 ساخت کد تخفیف\nحداکثر تعداد استفاده را بفرستید (۰ = نامحدود):", 4, 5);
    }

    public function saveMaxUses(BotContext $context, BotUser $admin, string $max): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'marketing')) {
            return;
        }
        $wizard = $admin->meta['disc_wizard'] ?? [];
        if (! $this->hasWizard($context, $wizard)) {
            return;
        }
        // «۰» is unlimited, as the prompt says — a reply with no number in it is not «۰». The digit
        // filter read «ده» or an emoji as nothing and nothing as unlimited, so a code meant for ten
        // people went out with no cap at all; «-5» was 5.
        $typed = Num::whole($max);
        if ($typed === null || $typed > PromoCode::MAX_USES) {
            $this->reask($context, $admin, 'discmaxuses', '❌ تعداد را با رقم بفرستید (۰ = نامحدود):');

            return;
        }
        $maxUses = $typed > 0 ? $typed : null;
        $wizard = array_merge($wizard, ['max_uses' => $maxUses]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => null, 'disc_wizard' => $wizard])]);

        // A code with a total cap of exactly one has nothing left to ask: one use in the whole shop
        // IS one use by one person. Every other cap does, and it is the question the wizard never
        // put — see pickPerUser().
        if ($maxUses === 1) {
            $this->publish($context, $admin, $wizard, perUser: 1);

            return;
        }

        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('۱ بار', callback_data: 'discpu:1'),
                InlineKeyboardButton::make('۲ بار', callback_data: 'discpu:2'),
                InlineKeyboardButton::make('۳ بار', callback_data: 'discpu:3'),
            )
            ->addRow(InlineKeyboardButton::make('♾ نامحدود', callback_data: 'discpu:0'))
            ->addRow(
                InlineKeyboardButton::make('◀️ مرحله قبل', callback_data: 'wizback'),
                InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel'),
            );

        $context->bot->sendMessage(
            text: "🎟 ساخت کد تخفیف (۵ از ۵)\n"
                .'🔢 سقف کل: '.($maxUses === null ? 'نامحدود' : Num::persian((string) $maxUses))."\n\n"
                ."هر کاربر چند بار بتواند از این کد استفاده کند؟\n"
                .'ℹ️ «۱ بار» یعنی کد بین چند نفر پخش می‌شود؛ «نامحدود» یعنی یک نفر می‌تواند تمام ظرفیت کد را خودش مصرف کند.',
            reply_markup: $kb,
        );
    }

    /**
     * «هر کاربر چند بار» — the step the create wizard did not have.
     *
     * `per_user_limit` has existed since the codes did, and the only way to reach it was to create
     * the code and then find «👤 هر کاربر» on its detail screen. Left alone it is NULL, and NULL
     * means unlimited: a code the seller capped at fifty uses so it could be posted to a channel was
     * a code the first person to see it could redeem fifty times. Nothing about the wizard said so,
     * and the gift codes beside it behave the opposite way — a gift code is one-per-person by a
     * unique index and cannot be anything else.
     *
     * A picker rather than a typed number, because these are the only answers anybody wants and the
     * step is on the way to somewhere: three taps and «نامحدود», with the consequence of each
     * spelled out on the prompt. The typed field on the detail screen still takes any number.
     */
    public function pickPerUser(BotContext $context, int $perUser): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }

        $admin = $context->user();
        $wizard = $admin->meta['disc_wizard'] ?? [];

        if (! $this->hasWizard($context, $wizard)) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $this->publish($context, $admin, $wizard, perUser: max(0, min(50, $perUser)), edit: true);
        $context->bot->answerCallbackQuery();
    }

    /**
     * Write the code and clear the bag — the one place the wizard's answers become a row.
     *
     * `updateOrCreate` re-runs on a code that already exists (the wizard doubles as «change this
     * code»), so `per_user_limit` is written from the answer just given and nothing else is
     * disturbed. Zero is stored as NULL, which is what «unlimited» is everywhere else in this table.
     *
     * @param  array<string, mixed>  $wizard
     */
    private function publish(BotContext $context, BotUser $admin, array $wizard, int $perUser, bool $edit = false): void
    {
        $maxUses = $wizard['max_uses'] ?? null;

        // Re-checked at the write, as saveCode() does at step 1: another admin — or a sale campaign,
        // which writes to this table — may have taken the word while this one picked the type and the
        // caps. This was an updateOrCreate by code, which rewrote THAT code in place: its value, its
        // caps, its «🟢» — a code already in a channel, now worth whatever was typed here.
        if (PromoCode::clash(DiscountCode::where('tenant_id', $context->tenant->id), (string) $wizard['code'])) {
            $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => null, 'disc_wizard' => null])]);
            $refusal = "❌ کد «{$wizard['code']}» همین حالا ساخته شد (احتمالاً توسط ادمین دیگر یا یک کمپین) و این یکی ساخته نشد.";
            $edit
                ? $context->bot->editMessageText(text: $refusal, reply_markup: $this->backTo('admin:discounts', '🔙 بازگشت'))
                : $context->bot->sendMessage(text: $refusal, reply_markup: $this->backTo('admin:discounts', '🔙 بازگشت'));

            return;
        }

        $code = DiscountCode::create([
            'tenant_id' => $context->tenant->id,
            'code' => $wizard['code'],
            'type' => $wizard['type'],
            'value' => (int) $wizard['value'],
            'max_uses' => $maxUses,
            'per_user_limit' => $perUser > 0 ? $perUser : null,
            'is_active' => true,
        ]);

        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => null, 'disc_wizard' => null])]);

        $val = $wizard['type'] === 'percent' ? "{$wizard['value']}٪" : number_format((int) $wizard['value']).' تومان';
        $text = "✅ کد تخفیف «{$wizard['code']}» ({$val}) ساخته شد.\n"
            .'🔢 سقف کل: '.($maxUses === null ? 'نامحدود' : Num::persian((string) $maxUses))."\n"
            .'👤 هر کاربر: '.($perUser > 0 ? Num::persian((string) $perUser).' بار' : 'نامحدود')."\n"
            .'⏳ انقضا: '.$this->expiryLabel($code);
        // The expiry is offered here rather than asked as a sixth step: a code with no end date is a
        // legitimate thing to want, and a seller who DOES want one should not have to go and find the
        // control afterwards — which is how every code this shop published came to be permanent.
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('⏳ تعیین تاریخ انقضا', callback_data: "dexp:{$code->id}"))
            ->addRow(
                InlineKeyboardButton::make('🎟 مشاهده کد', callback_data: "disc:{$code->id}"),
                InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:discounts'),
            );

        if ($edit) {
            $context->bot->editMessageText(text: $text, reply_markup: $kb);

            return;
        }

        $context->bot->sendMessage(text: $text, reply_markup: $kb);
    }

    /**
     * Is the bag whole? A torn one publishes nothing, and says so with a way out.
     *
     * @param  array<string, mixed>  $wizard
     */
    private function hasWizard(BotContext $context, array $wizard): bool
    {
        if (! empty($wizard['code']) && ! empty($wizard['type']) && isset($wizard['value'])) {
            return true;
        }

        $context->bot->sendMessage(
            text: "اطلاعات این کد تخفیف کامل نیست، پس ساخته نشد.\n"
                .'دوباره از ابتدا بسازید و مراحل را پشت‌هم کامل کنید.',
            reply_markup: $this->backTo('admin:discounts'),
        );

        return false;
    }

    public function detail(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $d = DiscountCode::where('tenant_id', $context->tenant->id)->find($id);
        if (! $d) {
            $context->bot->answerCallbackQuery(text: 'این کد تخفیف پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $val = $d->type === 'percent' ? "{$d->value}٪" : number_format($d->value).' تومان';
        // `applies_to` is nullable and «null» is the commonest value in it — a code that applies to
        // everything. Indexing the map with it raised a deprecation on every view of such a code.
        $scopeLabel = DiscountCode::ORDER_SCOPES[(string) $d->applies_to] ?? 'همه سفارش‌ها';
        // A code whose plan was deleted keeps pointing at it and matches nothing (DiscountCode::allowsPlan),
        // so it says so — «—» read as «no restriction», which is the opposite of what the code does.
        $planName = $d->plan_id ? (Plan::where('tenant_id', $context->tenant->id)->where('id', $d->plan_id)->value('name') ?? '⚠️ محصول حذف‌شده — روی هیچ سفارشی اعمال نمی‌شود') : 'همه محصولات';
        $groupName = $d->group_id ? (UserGroup::where('tenant_id', $context->tenant->id)->where('id', $d->group_id)->value('name') ?? '—') : 'همه گروه‌ها';
        $panelNames = $this->panelScopeLabel($context, $d);
        $kindLabel = DiscountCode::PRODUCT_KINDS[(string) $d->product_kind] ?? 'همه بخش‌ها';
        $customers = DB::table('discount_code_redemptions')->where('discount_code_id', $d->id)->distinct()->count('bot_user_id');
        $text = "🎟 کد تخفیف: {$d->code}\n━━━━━━━━━━━━━━\n"
            .'وضعیت: '.$this->state($d)[1]."\n"
            // Made by the bot for one customer — said first, because «این کد رو کی ساخته؟» is what a
            // seller asks of a code they do not remember making.
            .($d->auto_source ? '🤖 ساختهٔ خود ربات: '.(DiscountCode::AUTO_SOURCES[$d->auto_source] ?? DiscountCode::AUTO_SOURCES['auto'])."\n" : '')
            .'📊 استفاده: '.Num::persian((string) $d->used_count).' بار'.($customers > 0 ? ' · '.Num::persian((string) $customers).' مشتری' : '')."\n\n"
            ."💸 تخفیف: {$val}\n"
            .($d->type === 'percent' && $d->max_discount ? '🧢 سقف تخفیف: '.number_format($d->max_discount)." ت\n" : '')
            ."🔢 کل استفاده: {$d->used_count} از ".($d->max_uses ?? 'نامحدود')."\n"
            .'👤 هر کاربر: '.($d->per_user_limit ?? 'نامحدود')."\n"
            .'💵 حداقل خرید: '.($d->min_amount ? number_format($d->min_amount).' ت' : 'ندارد')."\n"
            .'🎯 فقط اولین خرید: '.($d->first_purchase_only ? '✅' : '❌')."\n"
            ."🔄 نوع سفارش: {$scopeLabel}\n"
            ."🏪 بخش: {$kindLabel}\n"
            .$this->kindConflict($context, $d)
            ."📦 محصول: {$planName}\n"
            ."🖥 پنل: {$panelNames}\n"
            ."👥 گروه: {$groupName}\n"
            // A personal code (a wheel, raffle or membership prize) names its one customer. Said here
            // because «چرا این کد برای مشتری من کار نمی‌کند؟» is otherwise unanswerable from this card:
            // every other line on it reads «no restriction».
            .($d->owner_telegram_id ? '🔒 فقط برای مشتری با شناسهٔ تلگرام '.$d->owner_telegram_id."\n" : '')
            .'🟡 شروع: '.$this->startLabel($d)."\n"
            .'⏳ انقضا: '.$this->expiryLabel($d)
            // An expired code is neither «فعال» nor «غیرفعال»: the switch is still on and the code
            // still refuses every order — which is why the state line at the top names the date.
            ."\n\n⚙️ تنظیمات کد:";
        $kb = InlineKeyboardMarkup::make();
        // The two things a seller opens a code for, first — they used to be the last row under fourteen
        // settings, which is how «چطور کد تخفیف رو غیرفعال یا حذف کنم؟» got asked.
        $kb->addRow(
            InlineKeyboardButton::make($d->is_active ? '⏸ غیرفعال کردن' : '▶️ فعال کردن', callback_data: "disctoggle:{$d->id}"),
            InlineKeyboardButton::make('🗑 حذف', callback_data: "discdelask:{$d->id}"),
        );
        CopyButton::addTo($kb, CopyButton::code($d->code));
        $kb->addRow(
            InlineKeyboardButton::make('🔢 سقف کل', callback_data: "dset:max_uses:{$d->id}"),
            InlineKeyboardButton::make('👤 هر کاربر', callback_data: "dset:per_user_limit:{$d->id}"),
        )
            ->addRow(
                InlineKeyboardButton::make('💵 حداقل خرید', callback_data: "dset:min_amount:{$d->id}"),
                InlineKeyboardButton::make('🧢 سقف تخفیف', callback_data: "dset:max_discount:{$d->id}"),
            )
            ->addRow(
                InlineKeyboardButton::make('🟡 زمان شروع', callback_data: "dstart:{$d->id}"),
                InlineKeyboardButton::make('⏳ تاریخ انقضا', callback_data: "dexp:{$d->id}"),
            )
            ->addRow(
                InlineKeyboardButton::make($d->first_purchase_only ? '🎯 اولین خرید: روشن' : '🎯 اولین خرید: خاموش', callback_data: "dfirst:{$d->id}"),
            )
            ->addRow(
                InlineKeyboardButton::make("🔄 {$scopeLabel}", callback_data: "dscope:{$d->id}"),
                InlineKeyboardButton::make('📦 محصول', callback_data: "dplan:{$d->id}"),
                InlineKeyboardButton::make('👥 گروه', callback_data: "dgrp:{$d->id}"),
            )
            ->addRow(
                InlineKeyboardButton::make("🏪 {$kindLabel}", callback_data: "dkind:{$d->id}"),
                InlineKeyboardButton::make('🖥 پنل‌ها', callback_data: "dpanels:{$d->id}"),
            )
            ->addRow($this->backFor($d));
        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    // ── «⏳ تاریخ انقضا» ─────────────────────────────────────────────────────────────────────
    //
    // `expires_at` has been on this table since the codes were born, and DiscountEntryScreen has
    // always refused a code past it — but nothing in the admin UI could SET it and no screen showed
    // it. A seller minting «۳۰٪ تا آخر هفته» had no way to make that true, so every code the shop
    // ever published was permanent, and taking one out of circulation meant remembering to come back
    // and switch it off by hand. «why coupon has not expire date?»
    //
    // The presets are what a promotion actually runs for; «تاریخ دلخواه» is the typed escape hatch,
    // and it takes a Jalali date as readily as a Gregorian one, because the seller announcing the
    // campaign is reading their own calendar.

    /** How long each preset button keeps the code alive, in days. */
    private const EXPIRY_PRESETS = [1, 3, 7, 14, 30, 90];

    public function expiryPicker(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }

        $d = DiscountCode::where('tenant_id', $context->tenant->id)->find($id);
        if (! $d) {
            $context->bot->answerCallbackQuery(text: 'این کد تخفیف پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $kb = InlineKeyboardMarkup::make();
        foreach (array_chunk(self::EXPIRY_PRESETS, 3) as $row) {
            $kb->addRow(...array_map(
                fn (int $days) => InlineKeyboardButton::make(
                    Num::persian((string) $days).' روز',
                    callback_data: "dexpset:{$id}:{$days}",
                ),
                $row,
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('✏️ تاریخ دلخواه', callback_data: "dexpask:{$id}"))
            ->addRow(InlineKeyboardButton::make('♾ بدون انقضا', callback_data: "dexpset:{$id}:0"))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "disc:{$id}"));

        $context->bot->editMessageText(
            text: "⏳ تاریخ انقضای کد «{$d->code}»\n━━━━━━━━━━━━━━\n"
                .'فعلاً: '.$this->expiryLabel($d)."\n\n"
                ."پس از این تاریخ، کد برای هیچ سفارشی پذیرفته نمی‌شود — بدون اینکه لازم باشد خودتان آن را خاموش کنید.\n"
                .'مدت را انتخاب کنید (از همین الان حساب می‌شود):',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** A preset: `$days` from now, or `0` for «no expiry at all». */
    public function setExpiry(BotContext $context, int $id, int $days): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }

        $d = DiscountCode::where('tenant_id', $context->tenant->id)->find($id);
        if (! $d) {
            $context->bot->answerCallbackQuery(text: 'این کد تخفیف پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        // Only the presets this screen offers — a hand-made callback must not schedule a code out to
        // the year 3000, and a negative one must not expire it in the past behind the seller's back.
        if ($days !== 0 && ! in_array($days, self::EXPIRY_PRESETS, true)) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $d->update(['expires_at' => $days > 0 ? now()->addDays($days)->endOfDay() : null]);
        $context->bot->answerCallbackQuery(text: $days > 0 ? 'تاریخ انقضا ثبت شد ✅' : 'بدون انقضا ✅');
        $this->detail($context, $id);
    }

    // ── The other end of the window ─────────────────────────────────────────────────────────
    //
    // `discount_codes.starts_at` has been read by DiscountEntryScreen and OrderPricing since they
    // were written — a code whose start has not arrived is refused at the invoice — and NOTHING on
    // this screen ever wrote it. Only the campaign wizard did. So a seller preparing «۳۰٪ برای جمعه»
    // could publish the code today and had no way to stop it working until Friday; the column that
    // exists for exactly that was reachable only by building a whole campaign.
    //
    // Same shape as the expiry control beside it, deliberately: presets in days from now, a typed
    // escape hatch, and «همین حالا» for clearing it. And `state()` now draws 🟡 for a code in this
    // window, so a seller cannot set one and then wonder why the code refuses every order while the
    // card says فعال — which is the bug this whole pass is named after, one column over.

    /** How many days ahead each preset schedules the start. */
    private const START_PRESETS = [1, 3, 7, 14, 30];

    public function startPicker(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }

        $d = DiscountCode::where('tenant_id', $context->tenant->id)->find($id);
        if (! $d) {
            $context->bot->answerCallbackQuery(text: 'این کد تخفیف پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $kb = InlineKeyboardMarkup::make();
        foreach (array_chunk(self::START_PRESETS, 3) as $row) {
            $kb->addRow(...array_map(
                fn (int $days) => InlineKeyboardButton::make(
                    Num::persian((string) $days).' روز دیگر',
                    callback_data: "dstartset:{$id}:{$days}",
                ),
                $row,
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('✏️ تاریخ دلخواه', callback_data: "dstartask:{$id}"))
            ->addRow(InlineKeyboardButton::make('▶️ همین حالا (بدون تأخیر)', callback_data: "dstartset:{$id}:0"))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "disc:{$id}"));

        $context->bot->editMessageText(
            text: "🟡 زمان شروع کد «{$d->code}»\n━━━━━━━━━━━━━━\n"
                .'فعلاً: '.$this->startLabel($d)."\n\n"
                ."تا پیش از این زمان، کد برای هیچ سفارشی پذیرفته نمی‌شود — می‌توانید از قبل منتشرش کنید.\n"
                .'زمان شروع را انتخاب کنید (از همین الان حساب می‌شود):',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** A preset: `$days` from now, or `0` for «valid immediately». */
    public function setStart(BotContext $context, int $id, int $days): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }

        $d = DiscountCode::where('tenant_id', $context->tenant->id)->find($id);
        if (! $d) {
            $context->bot->answerCallbackQuery(text: 'این کد تخفیف پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        // Only the presets this screen offers, for the same reason setExpiry() checks its own.
        if ($days !== 0 && ! in_array($days, self::START_PRESETS, true)) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $start = $days > 0 ? now()->addDays($days)->startOfDay() : null;

        // A start after the end is a code that can never be used, and nothing downstream would say
        // so — both predicates simply fail and the customer is told «نامعتبر». Refused here.
        if ($start && $d->expires_at && $start->greaterThanOrEqualTo($d->expires_at)) {
            $context->bot->answerCallbackQuery(
                text: 'زمان شروع باید قبل از تاریخ انقضا باشد. اول انقضا را جلوتر ببرید.',
                show_alert: true,
            );

            return;
        }

        $d->update(['starts_at' => $start]);
        $context->bot->answerCallbackQuery(text: $days > 0 ? 'زمان شروع ثبت شد ✅' : 'از همین حالا فعال است ✅');
        $this->detail($context, $id);
    }

    /** «✏️ تاریخ دلخواه» for the start date — same parser the expiry step uses. */
    public function askStartDate(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }

        if (! DiscountCode::where('tenant_id', $context->tenant->id)->whereKey($id)->exists()) {
            $context->bot->answerCallbackQuery(text: 'این کد تخفیف پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => "dstartdate:{$id}"])]);
        $context->bot->editMessageText(
            text: "🟡 زمان شروع را بفرستید — شمسی یا میلادی:\n"
                ."۱۴۰۵/۰۷/۰۱\n"
                ."۱۴۰۵/۰۷/۰۱ ۰۸:۰۰\n"
                ."2026-09-23\n\n"
                .'اگر ساعت ننویسید، ابتدای همان روز در نظر گرفته می‌شود.',
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    public function saveStartDate(BotContext $context, BotUser $admin, int $id, string $value): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'marketing')) {
            return;
        }

        $date = $this->parseExpiry($value, endOfDay: false);

        if (! $date) {
            $this->reask($context, $admin, "dstartdate:{$id}",
                "تاریخ نامعتبر است. این‌گونه بفرستید:\n۱۴۰۵/۰۷/۰۱  یا  ۱۴۰۵/۰۷/۰۱ ۰۸:۰۰  یا  2026-09-23");

            return;
        }

        $d = DiscountCode::where('tenant_id', $context->tenant->id)->find($id);
        if (! $d) {
            $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => null])]);
            $context->bot->sendMessage(text: 'این کد تخفیف دیگر وجود ندارد؛ شاید حذف شده باشد.', reply_markup: $this->backTo('admin:discounts', '🔙 بازگشت'));

            return;
        }

        // A past start is harmless — it means «already started» — so unlike the expiry step it is
        // accepted rather than refused, and normalised to «no delay» so the card does not carry a
        // 🟡 date that is behind us.
        if ($date->isPast()) {
            $date = null;
        }

        if ($date && $d->expires_at && $date->greaterThanOrEqualTo($d->expires_at)) {
            $this->reask($context, $admin, "dstartdate:{$id}",
                '🟡 این زمان بعد از تاریخ انقضای کد است و کد هرگز فعال نمی‌شود. زمان زودتری بفرستید:');

            return;
        }

        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => null])]);
        $d->update(['starts_at' => $date]);

        $context->bot->sendMessage(
            text: $date
                ? "✅ کد «{$d->code}» از ".Jalali::dateTime($date).' فعال می‌شود.'
                : "✅ کد «{$d->code}» از همین حالا فعال است.",
            reply_markup: $this->backTo("disc:{$d->id}", '🔙 بازگشت'),
        );
    }

    /** «۱۴۰۵/۰۷/۰۱ - ۰۸:۰۰ (۶ روز دیگر)» / «از همین حالا». */
    private function startLabel(DiscountCode $d): string
    {
        if (! $d->starts_at) {
            return 'از همین حالا (بدون تأخیر)';
        }

        if (! $this->hasNotStarted($d)) {
            return Jalali::dateTime($d->starts_at).' — شروع شده';
        }

        $days = (int) now()->diffInDays($d->starts_at, false);

        return Jalali::dateTime($d->starts_at)
            .' ('.($days >= 1 ? Num::persian((string) $days).' روز دیگر' : 'کمتر از یک روز دیگر').')';
    }

    /** «✏️ تاریخ دلخواه» — one prompt, one field, cancelable like every other typed step. */
    public function askExpiryDate(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }

        if (! DiscountCode::where('tenant_id', $context->tenant->id)->whereKey($id)->exists()) {
            $context->bot->answerCallbackQuery(text: 'این کد تخفیف پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => "dexpdate:{$id}"])]);
        $context->bot->editMessageText(
            text: "⏳ تاریخ انقضا را بفرستید — شمسی یا میلادی:\n"
                ."۱۴۰۵/۰۷/۰۱\n"
                ."۱۴۰۵/۰۷/۰۱ ۲۳:۵۹\n"
                ."2026-09-23\n\n"
                .'اگر ساعت ننویسید، پایان همان روز در نظر گرفته می‌شود.',
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    public function saveExpiryDate(BotContext $context, BotUser $admin, int $id, string $value): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'marketing')) {
            return;
        }

        $date = $this->parseExpiry($value);

        if (! $date) {
            $this->reask($context, $admin, "dexpdate:{$id}",
                "تاریخ نامعتبر است. این‌گونه بفرستید:\n۱۴۰۵/۰۷/۰۱  یا  ۱۴۰۵/۰۷/۰۱ ۲۳:۵۹  یا  2026-09-23");

            return;
        }

        // A date already behind us would switch the code off the moment it is saved, while the
        // screen went on reporting «ذخیره شد» — so it is refused where the seller can still fix it.
        if ($date->isPast()) {
            $this->reask($context, $admin, "dexpdate:{$id}", '⏳ این تاریخ گذشته است. یک تاریخ در آینده بفرستید:');

            return;
        }

        $d = DiscountCode::where('tenant_id', $context->tenant->id)->find($id);
        if (! $d) {
            $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => null])]);
            $context->bot->sendMessage(text: 'این کد تخفیف دیگر وجود ندارد؛ شاید حذف شده باشد.', reply_markup: $this->backTo('admin:discounts', '🔙 بازگشت'));

            return;
        }

        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => null])]);
        $d->update(['expires_at' => $date]);

        $context->bot->sendMessage(
            text: "✅ کد «{$d->code}» تا ".Jalali::dateTime($date).' معتبر است.',
            reply_markup: $this->backTo("disc:{$d->id}", '🔙 بازگشت'),
        );
    }

    /**
     * A typed expiry, in whichever calendar the seller thinks in, with or without a time of day.
     *
     * A bare date means the END of that day: a seller who writes «۱۴۰۵/۰۷/۰۱» means the code works
     * on the first, not that it died at midnight as the day began.
     */
    /**
     * @param  bool  $endOfDay  which end of a bare date (no time) is meant. An expiry typed as
     *                          «۱۴۰۵/۰۷/۰۱» means the code works all that day; a START typed the
     *                          same way means it works from the beginning of it. Defaulted to the
     *                          expiry reading, which is the one that existed first.
     */
    private function parseExpiry(string $value, bool $endOfDay = true): ?Carbon
    {
        $value = trim(Num::normalize($value));

        if ($withTime = When::parse($value)) {
            return $withTime;
        }

        if ($jalali = Jalali::parseDate($value)) {
            return $endOfDay ? $jalali->endOfDay() : $jalali->startOfDay();
        }

        foreach (['Y-m-d', 'Y/m/d'] as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $value, config('app.timezone'));
                if ($date && $date->format($format) === $value) {
                    return $endOfDay ? $date->endOfDay() : $date->startOfDay();
                }
            } catch (Throwable) {
            }
        }

        return null;
    }

    /** «۱۴۰۵/۰۷/۰۱ - ۲۳:۵۹ (۶ روز مانده)» / «منقضی شده» / «ندارد». */
    private function expiryLabel(DiscountCode $d): string
    {
        if (! $d->expires_at) {
            return 'ندارد (همیشه معتبر)';
        }

        if ($this->hasExpired($d)) {
            return Jalali::dateTime($d->expires_at).' — ⚪️ منقضی شده';
        }

        $days = (int) now()->diffInDays($d->expires_at, false);

        return Jalali::dateTime($d->expires_at)
            .' ('.($days >= 1 ? Num::persian((string) $days).' روز مانده' : 'کمتر از یک روز مانده').')';
    }

    private function hasExpired(DiscountCode $d): bool
    {
        return $d->expires_at !== null && $d->expires_at->isPast();
    }

    /**
     * Every use is spoken for — the second state this card refuses every order in while saying «فعال».
     *
     * The expiry version of this was found first and fixed: «An expired code is neither فعال nor
     * غیرفعال: the switch is still on and the code still refuses every order. Saying 🟢 فعال about
     * it sent sellers looking for the fault in the plan, the panel scope and the group — anywhere but
     * the date.» All of that is true word for word of a code whose `used_count` has reached
     * `max_uses`, and the customer is already being told so in plain Persian:
     * «ظرفیت استفاده از این کد تخفیف تکمیل شده است» (DiscountEntryScreen).
     *
     * The count was on screen as «۱۰۰ از ۱۰۰» — a number the seller has to read, subtract and
     * interpret, standing directly under a green dot telling them not to bother.
     *
     * Note this is the RESERVED count, not the redeemed one: usage is claimed when the code is
     * applied to an invoice and released if that invoice is cancelled (see the class docblock). So
     * this can be true while no money has arrived yet, which is exactly the state the seller wants
     * to see — it is why their code has stopped working.
     */
    private function isExhausted(DiscountCode $d): bool
    {
        return $d->max_uses !== null && (int) $d->used_count >= (int) $d->max_uses;
    }

    /**
     * Not started yet. Codes made by «🎟 ساخت کد جدید» never have a `starts_at` — the wizard has no
     * step for it and never wrote the column — but the lists are partitioned by who made the code,
     * not by the column, and nothing stops a code from acquiring one later. Cheap to answer here,
     * and the alternative is the third version of this same bug.
     */
    private function hasNotStarted(DiscountCode $d): bool
    {
        return $d->starts_at !== null && $d->starts_at->isFuture();
    }

    /**
     * The one place this screen decides what a code's state IS — dot and words together.
     *
     * Both renderings used to carry their own `match`, which is how the list and the detail card
     * could have disagreed. They are built from one call now.
     *
     * @return array{0: string, 1: string} dot, label
     */
    private function state(DiscountCode $d): array
    {
        return match (true) {
            $this->hasExpired($d) => ['⚪️', '⚪️ منقضی شده'],
            $this->isExhausted($d) => ['🈵', '🈵 ظرفیت تکمیل شده'],
            $this->hasNotStarted($d) => ['🟡', '🟡 هنوز شروع نشده ('.Jalali::dateTime($d->starts_at).')'],
            (bool) $d->is_active => ['🟢', '🟢 فعال'],
            default => ['🔴', '🔴 غیرفعال'],
        };
    }

    /**
     * Cycle a code's order-type scope: any → new → renew → top-up → any.
     *
     * «افزایش حجم/زمان/کاربر» is the service add-ons only — a wallet charge is never discountable
     * whatever this says (DiscountCode::closedFor).
     */
    public function cycleScope(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $d = DiscountCode::where('tenant_id', $context->tenant->id)->find($id);
        if (! $d) {
            $context->bot->answerCallbackQuery(text: 'این کد تخفیف پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        // A picker, not a cycle: seven choices walked one tap at a time was a guessing game.
        $current = (string) $d->applies_to;
        $kb = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(
            ($current === '' ? '✅ ' : '').'همه سفارش‌ها', callback_data: "dscopeset:{$d->id}:all",
        ));
        foreach (DiscountCode::ORDER_SCOPES as $key => $label) {
            $kb->addRow(InlineKeyboardButton::make(($current === $key ? '✅ ' : '').$label, callback_data: "dscopeset:{$d->id}:{$key}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "disc:{$d->id}"));

        $context->bot->editMessageText(text: Ui::screen(
            '🔄 نوع سفارش',
            'کد «'.$d->code.'» روی چه سفارش‌هایی اعمال شود؟',
            '«افزایش حجم/زمان/کاربر» هر سه را می‌گیرد؛ گزینه‌های بعدی فقط یکی از آن‌ها را.',
        ), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** One choice on the «🔄 نوع سفارش» picker. */
    public function setScope(BotContext $context, int $id, string $scope): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $d = DiscountCode::where('tenant_id', $context->tenant->id)->find($id);
        if (! $d) {
            $context->bot->answerCallbackQuery(text: 'این کد تخفیف پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        if ($scope !== 'all' && ! isset(DiscountCode::ORDER_SCOPES[$scope])) {
            $context->bot->answerCallbackQuery(text: 'این دکمه از یک پیام قدیمی است. صفحه را دوباره باز کنید.', show_alert: true);

            return;
        }
        $d->update(['applies_to' => $scope === 'all' ? null : $scope]);
        AuditLog::record($context->tenant->id, 'discount.scope', $context->telegramId(), $d, ['applies_to' => $d->applies_to]);
        $context->bot->answerCallbackQuery(text: 'نوع سفارش تغییر کرد ✅');
        $this->detail($context, $id);
    }

    /** «🏪 بخش»: همه بخش‌ها → فقط VPN → فقط سرویس‌های آماده → همه. */
    public function cycleKind(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $d = DiscountCode::where('tenant_id', $context->tenant->id)->find($id);
        if (! $d) {
            $context->bot->answerCallbackQuery(text: 'این کد تخفیف پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $d->update(['product_kind' => OrderKind::next($d->product_kind)]);
        $context->bot->answerCallbackQuery(text: 'بخش تغییر کرد ✅');
        $this->detail($context, $id);
    }

    /**
     * A warning line when the code's other fences already rule out the side it is fenced to — a
     * store-only code bound to a VPN plan, say, or limited to servers (which the store has none of).
     * Such a code matches nothing, and «🏪 بخش: فقط سرویس‌های آماده» alone would not say so.
     */
    private function kindConflict(BotContext $context, DiscountCode $d): string
    {
        if (! $d->product_kind) {
            return '';
        }
        $plan = $d->plan_id ? Plan::where('tenant_id', $context->tenant->id)->find($d->plan_id) : null;
        $planKind = $plan ? ($plan->is_manual ? 'product' : 'vpn') : null;
        if (($planKind !== null && $planKind !== $d->product_kind)
            || ($d->product_kind === 'product' && $d->panelScope() !== [])) {
            return "⚠️ «بخش» با محصول یا پنل‌های این کد جور نیست — روی هیچ سفارشی اعمال نمی‌شود.\n";
        }

        return '';
    }

    /**
     * Product picker: bind a code to a specific plan (or clear to all products).
     *
     * ── A name is not an identity ────────────────────────────────────────────────────────────
     *
     * «in select plan for coupon i cant know which plan is for which server? category?» The list was
     * `->orderBy('name')` printing `$p->name` and nothing else, so a shop with the same plan on three
     * servers showed «تک کاربره», «تک کاربره», «تک کاربره» and the seller picked one at random. Two
     * plans named «۲۰ گیگ» under different categories were likewise indistinguishable.
     *
     * So the row carries what actually separates one plan from another — volume, duration, price and
     * the SERVERS it sells on — and the category is a heading above its group, exactly as the admin
     * plan list draws it. The sort follows that list too: a seller who has arranged their catalogue
     * should meet it in the same order everywhere.
     *
     * And it PAGES. `take(30)` silently hid the 31st plan, which on a shop this size is a product the
     * code simply could not be bound to, with nothing on screen to say so.
     */
    public function planPicker(BotContext $context, int $id, int $page = 0): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }

        $d = DiscountCode::where('tenant_id', $context->tenant->id)->find($id);
        if (! $d) {
            $context->bot->answerCallbackQuery(text: 'این کد تخفیف پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $plans = Plan::where('tenant_id', $context->tenant->id)
            ->with(['category', 'locations.panel'])
            ->get()
            ->sortBy([
                fn ($a, $b) => ($a->category?->sort_order ?? 999) <=> ($b->category?->sort_order ?? 999),
                fn ($a, $b) => (string) ($a->category?->name ?? '') <=> (string) ($b->category?->name ?? ''),
                fn ($a, $b) => $a->durationHours() <=> $b->durationHours(),
                fn ($a, $b) => (int) $a->price_retail <=> (int) $b->price_retail,
            ])
            ->values();

        $total = $plans->count();
        $page = Pager::clamp($page, $total);
        $slice = $plans->slice(Pager::offset($page), Pager::PER_PAGE);

        $kb = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(
            ($d->plan_id ? '⬜️ ' : '✅ ').'♾ همه محصولات',
            callback_data: "dsetplan:{$id}:0",
        ));

        $heading = null;
        foreach ($slice as $p) {
            $category = $p->category?->name ?? 'بدون دسته';
            if ($category !== $heading) {
                // A heading, not an action.
                $kb->addRow(Ui::inert('─── 📂 '.$category.' ───'));
                $heading = $category;
            }

            $kb->addRow(InlineKeyboardButton::make(
                ((int) $d->plan_id === (int) $p->id ? '✅ ' : '').PlanLabel::adminRow($p),
                callback_data: "dsetplan:{$id}:{$p->id}",
            ));
        }

        Pager::addNav($kb, $total, $page, fn (int $pg) => "dplanpg:{$id}:{$pg}");
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "disc:{$id}"));

        $context->bot->editMessageText(
            text: $total === 0
                ? '📦 هنوز محصولی نساخته‌اید. از «کاتالوگ → محصولات» اضافه کنید.'
                : "📦 این کد برای کدام محصول معتبر باشد؟\n━━━━━━━━━━━━━━\n"
                    .'📄 '.Pager::label($total, $page)."\n"
                    ."هر ردیف: حجم · مدت · قیمت · سرور — و دسته‌بندی به‌صورت عنوان بالای گروه.\n\n"
                    .'فعلاً: '.($d->plan_id
                        ? (Plan::where('tenant_id', $context->tenant->id)->whereKey($d->plan_id)->value('name') ?? '⚠️ محصول حذف‌شده')
                        : 'همه محصولات'),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * One plan as a button: what it is, how long, what it costs, and where it runs.
     *
     * The servers come from the plan's locations, because a plan has no `panel_id` of its own — where
     * it sells IS the set of inbounds it is attached to. Two names at most: a longer list stops being
     * readable on a phone long before it stops being true, and «+۲» says there is more.
     */
    public function setPlan(BotContext $context, int $id, int $planId): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $d = DiscountCode::where('tenant_id', $context->tenant->id)->find($id);
        if (! $d) {
            $context->bot->answerCallbackQuery(text: 'این کد تخفیف پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        // A stale picker button whose plan has since been deleted used to fall through to `null` —
        // «همه محصولات», the WIDEST scope there is — and then say «ذخیره شد ✅». The seller had
        // asked to narrow the code and the bot widened it. Refused instead, and the code untouched.
        if ($planId !== 0 && ! Plan::where('tenant_id', $context->tenant->id)->whereKey($planId)->exists()) {
            $context->bot->answerCallbackQuery(text: 'این محصول دیگر وجود ندارد؛ چیزی تغییر نکرد. از فهرست تازه انتخاب کنید.', show_alert: true);
            $this->planPicker($context, $id);

            return;
        }

        $d->update(['plan_id' => $planId > 0 ? $planId : null]);
        $context->bot->answerCallbackQuery(text: 'ذخیره شد ✅');
        $this->detail($context, $id);
    }

    /**
     * «🖥 پنل: …» — every server the code works on, or «همه پنل‌ها».
     *
     * Names, not a count: «۲ پنل» tells the seller they restricted it and not to what, and the whole
     * point of the restriction is which servers it names. A panel deleted since is dropped from the
     * line rather than printed as «—», because the code's real scope is the ones that still exist.
     */
    private function panelScopeLabel(BotContext $context, DiscountCode $d): string
    {
        $scope = $d->panelScope();
        if ($scope === []) {
            return 'همه پنل‌ها';
        }

        $names = $context->tenant->panels()->whereKey($scope)->orderBy('name')->pluck('name')->all();

        return $names === [] ? 'همه پنل‌ها' : implode('، ', $names);
    }

    /**
     * The server tick list: which panels this code may be used on.
     *
     * A tick list because the seller asked for «یا دو پنل» — a single-choice picker cannot express
     * two — and «همه پنل‌ها» is stored as an EMPTY list rather than as every id, so a panel added
     * next month is covered by an unrestricted code instead of being silently left out of it.
     */
    public function panelPicker(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $d = DiscountCode::where('tenant_id', $context->tenant->id)->find($id);
        if (! $d) {
            $context->bot->answerCallbackQuery(text: 'این کد تخفیف پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $panels = $context->tenant->panels()->orderBy('name')->take(30)->get();
        $scope = $d->panelScope();

        $kb = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(
            ($scope === [] ? '✅ ' : '⬜️ ').'♾ همه پنل‌ها',
            callback_data: "dsetpanels:{$id}:0",
        ));
        foreach ($panels as $panel) {
            $kb->addRow(InlineKeyboardButton::make(
                (in_array($panel->id, $scope, true) ? '✅ ' : '⬜️ ').$panel->name,
                callback_data: "dsetpanels:{$id}:{$panel->id}",
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "disc:{$id}"));

        $context->bot->editMessageText(
            text: $panels->isEmpty()
                ? '🖥 هنوز پنلی اضافه نکرده‌اید. از «کاتالوگ → پنل‌ها» اضافه کنید.'
                : "🖥 این کد روی کدام پنل‌ها معتبر باشد؟\n━━━━━━━━━━━━━━\n"
                    ."با انتخاب یک پنل، کد روی همهٔ محصولات آن پنل کار می‌کند. می‌توانید چند پنل را انتخاب کنید.\n\n"
                    .'فعلاً: '.$this->panelScopeLabel($context, $d),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Tick or untick one panel; `0` is «همه پنل‌ها», which clears the list. */
    public function togglePanel(BotContext $context, int $id, int $panelId): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $d = DiscountCode::where('tenant_id', $context->tenant->id)->find($id);
        if (! $d) {
            $context->bot->answerCallbackQuery(text: 'این کد تخفیف پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        if ($panelId === 0) {
            $d->update(['panel_ids' => null]);
            $context->bot->answerCallbackQuery(text: 'همه پنل‌ها ✅');
            $this->panelPicker($context, $id);

            return;
        }

        // Another shop's panel id must not land in the list — it would be a restriction nobody can
        // see on the screen and every order would fail it.
        if (! $context->tenant->panels()->whereKey($panelId)->exists()) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد.', show_alert: true);

            return;
        }

        $scope = $d->panelScope();
        $scope = in_array($panelId, $scope, true)
            ? array_values(array_diff($scope, [$panelId]))
            : array_values(array_unique([...$scope, $panelId]));

        // Everything ticked collapses back to «all», so an unrestricted code stays unrestricted as
        // the shop grows instead of being pinned to the panels that happened to exist today.
        $d->update(['panel_ids' => DiscountCodeAdmin::panelScope($scope, $context->tenant->panels()->pluck('id')->map(fn ($id) => (int) $id)->all())]);

        $context->bot->answerCallbackQuery(text: 'ذخیره شد ✅');
        $this->panelPicker($context, $id);
    }

    /** Group picker: bind a code to a specific customer group (or clear to all groups). */
    public function groupPicker(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $groups = UserGroup::where('tenant_id', $context->tenant->id)->orderBy('name')->take(30)->get();
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('♾ همه گروه‌ها', callback_data: "dsetgrp:{$id}:0"));
        foreach ($groups as $g) {
            $kb->addRow(InlineKeyboardButton::make($g->name, callback_data: "dsetgrp:{$id}:{$g->id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "disc:{$id}"));
        $context->bot->editMessageText(
            text: $groups->isEmpty() ? '👥 هنوز گروهی نساخته‌اید. از «کاربران → گروه‌های کاربری» بسازید.' : '👥 این کد برای کدام گروه معتبر باشد؟',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function setGroup(BotContext $context, int $id, int $groupId): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $d = DiscountCode::where('tenant_id', $context->tenant->id)->find($id);
        if ($d) {
            $ok = $groupId === 0 || UserGroup::where('tenant_id', $context->tenant->id)->whereKey($groupId)->exists();
            $d->update(['group_id' => $ok && $groupId > 0 ? $groupId : null]);
        }
        $context->bot->answerCallbackQuery(text: 'ذخیره شد ✅');
        $this->detail($context, $id);
    }

    public function askField(BotContext $context, string $key, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        if (! in_array($key, ['max_uses', 'per_user_limit', 'min_amount', 'max_discount'], true)) {
            $context->bot->answerCallbackQuery();

            return;
        }
        $u = $context->user();
        $u->update(['meta' => array_merge($u->meta ?? [], ['awaiting' => "dfield:{$key}:{$id}"])]);
        $labels = ['max_uses' => 'سقف کل استفاده', 'per_user_limit' => 'محدودیت هر کاربر', 'min_amount' => 'حداقل مبلغ خرید', 'max_discount' => 'سقف مبلغ تخفیف'];
        $context->bot->editMessageText(text: "مقدار جدید «{$labels[$key]}» را بفرستید (۰ = نامحدود/ندارد):", reply_markup: $this->cancelRow(false));
        $context->bot->answerCallbackQuery();
    }

    public function saveField(BotContext $context, BotUser $admin, string $payload, string $value): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'marketing')) {
            return;
        }
        [$key, $id] = array_pad(explode(':', $payload, 2), 2, null);
        // Read the way the create wizard reads it: Persian digits and «۵۰٬۰۰۰» are numbers, and «-5»,
        // «1.5» or «1e3» are refused — is_numeric() let all three through, and «-5» on a cap became
        // «نامحدود» while «۵۰۰۰۰» was refused.
        $num = in_array($key, ['max_uses', 'per_user_limit', 'min_amount', 'max_discount'], true) ? Num::whole($value) : null;
        $ceiling = in_array($key, ['max_uses', 'per_user_limit'], true) ? PromoCode::MAX_USES : PromoCode::MAX_TOMAN;
        if ($num === null || $num > $ceiling) {
            $this->reask($context, $admin, "dfield:{$payload}", '❌ فقط یک عدد صحیح با رقم بفرستید (۰ = نامحدود):');

            return;
        }
        $d = DiscountCode::where('tenant_id', $context->tenant->id)->find((int) $id);
        if (! $d) {
            $context->bot->sendMessage(
                text: 'این کد تخفیف دیگر وجود ندارد؛ شاید حذف شده باشد.',
                reply_markup: InlineKeyboardMarkup::make()->addRow(
                    InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:discounts'),
                ),
            );

            return;
        }
        $d->update([$key => $num > 0 ? $num : null]);
        $context->bot->sendMessage(text: '✅ ذخیره شد.', reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "disc:{$id}")));
    }

    public function toggleFirstPurchaseOnly(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        if ($d = DiscountCode::where('tenant_id', $context->tenant->id)->find($id)) {
            $d->update(['first_purchase_only' => ! $d->first_purchase_only]);
            $context->bot->answerCallbackQuery(text: $d->first_purchase_only ? 'فقط اولین خرید ✅' : 'برای همه خریدها');
            $this->detail($context, $id);
        } else {
            $context->bot->answerCallbackQuery(text: 'این کد تخفیف پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }
    }

    public function toggle(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        if ($d = DiscountCode::where('tenant_id', $context->tenant->id)->find($id)) {
            $d->update(['is_active' => ! $d->is_active]);
            $context->bot->answerCallbackQuery(text: $d->is_active ? 'فعال شد ✅' : 'غیرفعال شد');
            $this->detail($context, $id);
        } else {
            $context->bot->answerCallbackQuery(text: 'این کد تخفیف پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }
    }

    /** Back from a code to the list it was opened from: the bot's codes of its kind, or the seller's own. */
    private function backFor(DiscountCode $d): InlineKeyboardButton
    {
        $source = isset(DiscountCode::AUTO_SOURCES[(string) $d->auto_source]) ? $d->auto_source : 'auto';

        return $d->auto_source
            ? InlineKeyboardButton::make('🔙 بازگشت', callback_data: "discautol:{$source}:0")
            : InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:discounts');
    }

    /**
     * «🗑 حذف». A code nobody ever used goes for good. A used one is not deleted: its redemptions are what
     * a per-customer limit counts, and deleting the code deletes them with it (cascade) — so a customer
     * could spend a re-made code of the same name again. It is switched off, or archived: off every list,
     * refusing every order, its history kept.
     */
    public function confirmDelete(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $d = DiscountCode::where('tenant_id', $context->tenant->id)->find($id);
        if (! $d) {
            $context->bot->answerCallbackQuery(text: 'این کد تخفیف پیدا نشد؛ ممکن است حذف شده باشد.');

            return;
        }
        if ($d->wasUsed()) {
            $kb = InlineKeyboardMarkup::make();
            if ($d->is_active) {
                $kb->addRow(InlineKeyboardButton::make('⏸ فقط غیرفعال شود', callback_data: "discoff:{$id}"));
            }
            $kb->addRow(InlineKeyboardButton::make('🗄 بایگانی (از فهرست برداشته شود)', callback_data: "discarch:{$id}"))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "disc:{$id}"));
            $context->bot->editMessageText(
                text: "🗑 حذف کد «{$d->code}»\n━━━━━━━━━━━━━━\n"
                    .'این کد '.Num::persian((string) $d->used_count)." بار روی سفارش استفاده شده است؛ حذفش سابقهٔ استفادهٔ مشتری‌ها را هم پاک می‌کند.\n\n"
                    ."⏸ غیرفعال: کد می‌ماند ولی دیگر روی هیچ فاکتوری نمی‌نشیند.\n"
                    .'🗄 بایگانی: غیرفعال می‌شود و از فهرست هم برداشته می‌شود؛ سابقه‌اش می‌ماند.',
                reply_markup: $kb,
            );
            $context->bot->answerCallbackQuery();

            return;
        }
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "discdel:{$id}"))
            ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "disc:{$id}"));
        $context->bot->editMessageText(text: "⚠️ حذف کد تخفیف «{$d->code}»؟ این کد هنوز استفاده نشده و برای همیشه پاک می‌شود.", reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $d = DiscountCode::where('tenant_id', $context->tenant->id)->find($id);
        if ($d && $d->wasUsed()) {
            // A hand-made or replayed «discdel» on a used code: never delete its history; ask instead.
            $this->confirmDelete($context, $id);

            return;
        }
        $auto = $d?->auto_source;
        if ($d) {
            DiscountCodeAdmin::deleteUnused($d);
        }
        $context->bot->answerCallbackQuery(text: 'حذف شد 🗑');
        $auto ? $this->autoIndex($context) : $this->index($context);
    }

    /** «⏸ فقط غیرفعال شود» from the delete prompt: off, never on — unlike the toggle. */
    public function switchOff(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        if ($d = DiscountCode::where('tenant_id', $context->tenant->id)->find($id)) {
            $d->update(['is_active' => false]);
            $context->bot->answerCallbackQuery(text: 'غیرفعال شد');
            $this->detail($context, $id);
        } else {
            $context->bot->answerCallbackQuery(text: 'این کد تخفیف پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }
    }

    /** «🗄 بایگانی»: off, and off every list; its usage history stays. */
    public function archive(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $d = DiscountCode::where('tenant_id', $context->tenant->id)->find($id);
        if (! $d) {
            $context->bot->answerCallbackQuery(text: 'این کد تخفیف پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        DiscountCodeAdmin::archive($context->tenant, $d, (int) $context->user()->telegram_id);
        $context->bot->answerCallbackQuery(text: '🗄 بایگانی شد');
        $d->auto_source ? $this->autoIndex($context) : $this->index($context);
    }

    /**
     * «🛡 سقف تخفیف» — the most any code may take off the list price.
     *
     * One number rather than a per-code setting, because the hole it closes is a combination: each
     * code looked reasonable where it was typed, and a customer-group discount underneath one of
     * them is what carried the total somewhere nobody chose. A per-code cap already exists
     * («🧢 سقف تخفیف» on each code) and cannot see the stack. See Support\PriceFloor.
     */
    public function askCeiling(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => 'discceiling'])]);
        $context->bot->editMessageText(
            text: "🛡 سقف تخفیف فروشگاه\n━━━━━━━━━━━━━━\n"
                ."بیشترین درصدی که هر کد تخفیف می‌تواند از قیمت اصلی کم کند را بفرستید (۱ تا ۱۰۰).\n\n"
                .'۱۰۰ یعنی بدون سقف. این عدد روی جمع تخفیف‌ها اعمال می‌شود، نه روی تک‌تک آن‌ها — '
                .'پس تخفیف گروه کاربری هم در همین سقف حساب می‌شود.',
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    public function saveCeiling(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'marketing')) {
            return;
        }
        // intOrNull, so «صد» is refused rather than read as zero — and zero here would be a shop
        // whose every code is worth nothing, which nobody means to type.
        $percent = Num::intOrNull($value);
        if ($percent === null || $percent < 1 || $percent > 100) {
            $this->reask($context, $admin, 'discceiling', 'عدد نامعتبر است (۱ تا ۱۰۰). دوباره بفرستید:');

            return;
        }
        PriceFloor::save($context->tenant, $percent);
        AuditLog::record($context->tenant->id, 'price_floor.set', (int) $admin->telegram_id, $context->tenant, ['max_discount_percent' => $percent]);
        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
        $context->bot->sendMessage(
            text: $percent >= 100
                ? '✅ سقف تخفیف برداشته شد.'
                : '✅ از این پس هیچ کدی بیش از '.Num::persian((string) $percent).'٪ قیمت اصلی را کم نمی‌کند.',
            reply_markup: $this->backTo('admin:discounts', '🔙 بازگشت'),
        );
    }

    /** «🌐 تخفیف همگانی: ٪۲۰ تا ۵ ساعت دیگر» / «🌐 تخفیف همگانی: خاموش» — the state on the button itself. */
    private function globalLabel(Tenant $tenant): string
    {
        $percent = GlobalDiscount::percentFor($tenant);
        if ($percent === 0) {
            return '🌐 تخفیف همگانی: خاموش';
        }
        $ends = GlobalDiscount::endsAt($tenant);

        return '🌐 تخفیف همگانی: ٪'.Num::persian((string) $percent).($ends ? ' · '.TransferRules::timeLeft($ends).' مانده' : '');
    }

    public function askGlobal(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing') || $this->inheritsSale($context)) {
            return;
        }
        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => 'discglobal'])]);
        $context->bot->editMessageText(
            text: "🌐 تخفیف همگانی\n━━━━━━━━━━━━━━\n"
                ."یک درصد تخفیف برای همهٔ محصولات و برای همهٔ مشتری‌ها، بدون نیاز به کد. نمایندگان از آن بی‌بهره‌اند.\n\n"
                ."اگر مشتری تخفیف گروه کاربری هم داشته باشد، بزرگ‌تر از این دو اعمال می‌شود (جمع نمی‌شوند)؛ کد تخفیف روی قیمتِ بعد از آن هم اعمال می‌شود.\n\n"
                .'درصد را بفرستید (۱ تا ۹۹). ۰ یعنی خاموش:',
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    public function saveGlobalPercent(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'marketing') || $this->inheritsSale($context)) {
            return;
        }
        $percent = Num::intOrNull($value);
        // 100 would make everything free by one mistyped digit; the seller's ceiling is the place for that.
        if ($percent === null || $percent < 0 || $percent > 99) {
            $this->reask($context, $admin, 'discglobal', 'عدد نامعتبر است (۰ تا ۹۹). دوباره بفرستید:');

            return;
        }
        if ($percent === 0) {
            GlobalDiscount::save($context->tenant, 0);
            AuditLog::record($context->tenant->id, 'global_discount.set', (int) $admin->telegram_id, $context->tenant, ['percent' => 0]);
            $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
            $context->bot->sendMessage(text: '✅ تخفیف همگانی خاموش شد.', reply_markup: $this->backTo('admin:discounts', '🔙 بازگشت'));

            return;
        }
        $meta = array_merge($admin->meta ?? [], ['global_discount_wizard' => ['percent' => $percent]]);
        $admin->update(['meta' => $meta]);
        $this->ask(
            $context,
            $admin->fresh() ?? $admin,
            'discglobalend',
            'تخفیف چند ساعت دیگر تمام شود؟ عدد ساعت را بفرستید (مثلاً ۴۸). ۰ یعنی بدون پایان — تا وقتی خودتان خاموشش کنید:',
        );
    }

    /**
     * A reseller's sub-bot inherits the owner's sale and code switch (OfferCode::source), so a write
     * to its own tenant would change nothing. Tells the admin so, and reports true.
     */
    private function inheritsSale(BotContext $context): bool
    {
        if (! $context->tenant->isReseller()) {
            return false;
        }
        $context->bot->sendMessage(text: 'تخفیف همگانی و ورود کد تخفیف را فروشگاه اصلی تعیین می‌کند و برای ربات شما همان اعمال می‌شود.', reply_markup: $this->backTo('admin:discounts', '🔙 بازگشت'));

        return true;
    }

    public function saveGlobalHours(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'marketing') || $this->inheritsSale($context)) {
            return;
        }
        $percent = (int) ($admin->meta['global_discount_wizard']['percent'] ?? 0);
        if ($percent < 1) {
            $context->bot->sendMessage(text: 'نشست منقضی شد. دوباره از «🌐 تخفیف همگانی» شروع کنید.', reply_markup: $this->backTo('admin:discounts', '🔙 بازگشت'));

            return;
        }
        $hours = Num::intOrNull($value);
        if ($hours === null || $hours < 0 || $hours > 24 * 365) {
            $this->reask($context, $admin, 'discglobalend', 'عدد نامعتبر است (ساعت، ۰ تا ۸۷۶۰). دوباره بفرستید:');

            return;
        }
        GlobalDiscount::save($context->tenant, $percent, $hours);
        AuditLog::record($context->tenant->id, 'global_discount.set', (int) $admin->telegram_id, $context->tenant, ['percent' => $percent, 'hours' => $hours]);
        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
        $context->bot->sendMessage(
            text: '✅ تخفیف همگانی ٪'.Num::persian((string) $percent).' فعال شد'.($hours > 0 ? ' و '.Num::persian((string) $hours).' ساعت دیگر تمام می‌شود.' : ' و تا خاموش‌کردنش ادامه دارد.'),
            reply_markup: $this->backTo('admin:discounts', '🔙 بازگشت'),
        );
    }
}
