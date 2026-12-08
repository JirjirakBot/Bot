<?php

namespace App\Bot\Screens;

use App\Bot\BotHandlers;
use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\ResellerApplication;
use App\Models\ResellerLevel;
use App\Models\Tenant;
use App\Services\PricingService;
use App\Support\AdminNav;
use App\Support\CustomerNotice;
use App\Support\Exemptions;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\Pager;
use App\Support\ResellerApplications;
use App\Support\ResellerBotState;
use App\Support\ResellerDiscountCodes;
use App\Support\ResellerProgram;
use App\Support\ResellerRemoval;
use App\Support\ResellerInfo;
use App\Support\Ui;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The people who sell this shop's plans under their own bot.
 *
 * A reseller is a tenant with a parent: their own customers and wallet, the parent's catalogue and
 * policy. This screen is the parent's side — approve or refuse an application, set the tier and
 * discount (or remove it), add or deduct credit, choose which panels they may sell from, and
 * suspend when it goes wrong.
 *
 * ── Suspension is confirmed; approval is not ────────────────────────────────────────────────
 *
 * Approving a reseller is reversible by suspending them. Suspending one stops a live business
 * mid-trade — their customers cannot buy and their bot starts refusing — so it asks first. That
 * asymmetry is the rule this file follows rather than «confirm everything», which trains people to
 * tap through confirmations without reading them.
 */
class ResellerAdminScreen extends BotScreen
{
    /** The bag key of «➖ کسر از اعتبار» — cleared with every other `*_wizard` on cancel. */
    private const DEBIT = 'resdebit_wizard';

    public function index(BotContext $context, int $page = 0): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }

        $total = Reseller::where('parent_tenant_id', $context->tenant->id)->count();
        $page = Pager::clamp($page, $total);
        $resellers = Reseller::where('parent_tenant_id', $context->tenant->id)->with('botUser')->latest('id')
            ->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        // An empty list is where a programme STARTS, so it offers the two ways to start one — the
        // settings an applicant sees, and adding somebody directly — instead of a dead end that
        // could only go back to the root.
        if ($resellers->isEmpty()) {
            $context->bot->editMessageText(
                text: Ui::screen('🤝 نمایندگان',
                    'هنوز نماینده‌ای ندارید.',
                    '',
                    '• ➕ افزودن نماینده — یکی از مشتریان را مستقیم نماینده کنید',
                    '• ⚙️ تنظیمات نمایندگی — پذیرش درخواست، تخفیف و سقف‌های نمایندهٔ تازه، متن معرفی',
                ),
                reply_markup: InlineKeyboardMarkup::make()
                    ->addRow(InlineKeyboardButton::make('➕ افزودن نماینده', callback_data: 'rshadd', style: Ui::PRIMARY))
                    ->addRow(InlineKeyboardButton::make('⚙️ تنظیمات نمایندگی', callback_data: 'rshub'))
                    ->addRow($this->applicationsButton())
                    ->addRow(AdminNav::sectionBack($context->tenant, 'admin:people')),
            );
            $context->bot->answerCallbackQuery();

            return;
        }

        $kb = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make('➕ افزودن نماینده', callback_data: 'rshadd', style: Ui::PRIMARY),
            InlineKeyboardButton::make('⚙️ تنظیمات نمایندگی', callback_data: 'rshub'),
        );
        // The applications waiting on a decision, with their answers and conversation, one tap away.
        // Always there, not only while some are pending: the file of past decisions hangs off it too.
        $kb->addRow($this->applicationsButton((int) $context->tenant->id));
        foreach ($resellers as $r) {
            // The marker AND the word. «🔴 Soheyl» alone left a seller guessing what red meant. A refused
            // application is no longer here at all (its row is soft-deleted; its file is in «📜
            // بررسی‌شده‌ها»), so 🔴 is only ever a reseller who was stopped.
            [$emoji, $word] = self::statusMark($r);
            $name = Ui::label((string) ($r->botUser?->first_name ?: $r->botUser?->telegram_id), 24);
            $kb->addRow(InlineKeyboardButton::make("{$emoji} {$name} · {$word}", callback_data: "adminres:{$r->id}"));
        }
        Pager::addNav($kb, $total, $page, fn (int $pg) => "respage:{$pg}");
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:people'));

        $context->bot->editMessageText(
            text: "🤝 لیست نمایندگان\n📄 ".Pager::label($total, $page)."\n"
                ."🟢 فعال · ⏳ در انتظار تأیید · ⌛ منقضی (N2) · 🔴 تعلیق‌شده\n"
                .'یکی را انتخاب کنید:',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** «📥 درخواست‌های نمایندگی» — with the count of those waiting, when there are any. */
    private function applicationsButton(?int $tenantId = null): InlineKeyboardButton
    {
        $waiting = $tenantId !== null ? ResellerApplicationScreen::pendingCount($tenantId) : 0;

        return InlineKeyboardButton::make(
            '📥 درخواست‌های نمایندگی'.($waiting > 0 ? ' ('.Num::persian((string) $waiting).')' : ''),
            callback_data: 'rapps',
        );
    }

    public function detail(BotContext $context, int $resellerId): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }

        $r = Reseller::where('parent_tenant_id', $context->tenant->id)->with('botUser')->find($resellerId);
        if (! $r) {
            $context->bot->answerCallbackQuery(text: 'این نماینده پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $u = $r->botUser;
        $expiry = $r->isAdvanced() ? Jalali::date($r->expires_at, 'بدون انقضا') : '—';
        $ceiling = $r->isAdvanced() ? number_format($r->credit_ceiling).' ت' : '—';
        $text = "🤝 نماینده\n━━━━━━━━━━━━━━\n"
            .'کاربر: '.($u->first_name ?? '-')." ({$u?->telegram_id})\n"
            .'وضعیت: '.Ui::resellerStatus((string) $r->status).($r->isExpired() ? ' (منقضی)' : '')."\n"
            ."🎖 سطح: {$r->tierLabel()}\n"
            .'💳 اعتبار: '.number_format($r->credit)." تومان\n"
            .'💲 سطح قیمت: '.($r->priceLevel ? $r->priceLevel->name.' — هر گیگ '.number_format($r->priceLevel->price_per_gb).' تومان' : 'ندارد')."\n"
            .'٪ تخفیف (هزینه خرید): '.$r->discountLabel().($r->levelPerGb() !== null ? ' (روی پلن‌های حجمی، سطح جایش را می‌گیرد)' : '')."\n"
            .$this->fixedPriceNote($context, $r)
            ."🧾 سقف بدهی (N2): {$ceiling}\n"
            ."⏳ انقضای نمایندگی (N2): {$expiry}\n"
            .'📉 کف خرید ماهانه: '.number_format($r->monthly_min)." تومان\n"
            .'🤖 ربات‌ها: '.$r->liveBots()->count().' از '.$r->maxBots()."\n"
            .'🎟 کد تخفیف — خرید خودش: '.ResellerDiscountCodes::stateLabel($r, ResellerDiscountCodes::OWN)
            .' · ربات نماینده: '.ResellerDiscountCodes::stateLabel($r, ResellerDiscountCodes::SUB)
            ."\n\n".ResellerInfo::capabilityText($r);

        $kb = InlineKeyboardMarkup::make();
        if ($r->status === 'pending') {
            $kb->addRow(
                InlineKeyboardButton::make('✅ تأیید', callback_data: "rapprove:{$r->id}"),
                InlineKeyboardButton::make('❌ رد', callback_data: "rreject:{$r->id}"),
            );
            // What they answered, who they are in the shop, and the conversation — the application's file.
            if ($app = ResellerApplications::forPendingReseller($r)) {
                $kb->addRow(InlineKeyboardButton::make('📋 فرم و گفتگوی درخواست', callback_data: "rapp:{$app->id}"));
            }
        }
        $kb->addRow(
            InlineKeyboardButton::make('🎖 سطح: '.($r->isAdvanced() ? 'N2 → N' : 'N → N2'), callback_data: "arestier:{$r->id}"),
            InlineKeyboardButton::make('💲 سطح قیمت', callback_data: "areslvl:{$r->id}"),
        );
        // «🎖 امتیاز اعتماد» (Support\ResellerTrust): the score breakdown, recompute and «🔒 قفل سطح».
        $kb->addRow(InlineKeyboardButton::make(
            '🎖 امتیاز: '.($r->trust_score !== null ? Num::persian((string) $r->trust_score) : '—').($r->level_locked ? ' · 🔒 قفل' : ''),
            callback_data: "aresscore:{$r->id}",
        ));
        $kb->addRow(
            InlineKeyboardButton::make('٪۱۰', callback_data: "aresdisc:{$r->id}:10"),
            InlineKeyboardButton::make('٪۱۵', callback_data: "aresdisc:{$r->id}:15"),
            InlineKeyboardButton::make('٪۲۰', callback_data: "aresdisc:{$r->id}:20"),
            InlineKeyboardButton::make('٪۳۰', callback_data: "aresdisc:{$r->id}:30"),
        );
        // A figure the presets do not cover, and — because terms differ from one reseller to the
        // next — no discount at all. «حذف» only while there is one to remove.
        $discountRow = [InlineKeyboardButton::make('✏️ درصد دلخواه', callback_data: "aresdiscset:{$r->id}")];
        if ($r->hasDiscount()) {
            $discountRow[] = InlineKeyboardButton::make('🗑 حذف تخفیف', callback_data: "aresdisc:{$r->id}:0");
        }
        $kb->addRow(...$discountRow);
        $kb->addRow(
            InlineKeyboardButton::make('➕ ۱۰۰هزار اعتبار', callback_data: "arescred:{$r->id}:100000"),
            InlineKeyboardButton::make('➕ ۵۰۰هزار اعتبار', callback_data: "arescred:{$r->id}:500000"),
        );
        $kb->addRow(InlineKeyboardButton::make('➖ کسر از اعتبار', callback_data: "aresdebit:{$r->id}"));
        if ($r->isAdvanced()) {
            $kb->addRow(
                InlineKeyboardButton::make('🧾 سقف بدهی', callback_data: "aresceil:{$r->id}"),
                InlineKeyboardButton::make('⏳ +۳۰ روز', callback_data: "aresexp:{$r->id}:30"),
                InlineKeyboardButton::make('♾ بدون انقضا', callback_data: "aresexp:{$r->id}:0"),
            );
        }
        $kb->addRow(
            InlineKeyboardButton::make('📉 کف خرید ماهانه', callback_data: "aresmin:{$r->id}"),
            InlineKeyboardButton::make('🔐 پنل‌های مجاز', callback_data: "arespanels:{$r->id}"),
        );
        $kb->addRow(
            InlineKeyboardButton::make('🤖 ربات‌های نماینده ('.$r->liveBots()->count().')', callback_data: "aresbots:{$r->id}"),
            InlineKeyboardButton::make('🔢 سقف ربات: '.$r->maxBots(), callback_data: "aresmaxbots:{$r->id}"),
        );
        // The two discount-code switches for THIS reseller, each cycling «پیش‌فرض» → «روشن» → «خاموش».
        // «پیش‌فرض» follows «⚙️ تنظیمات نمایندگی» live; the other two pin this reseller either way.
        foreach (ResellerDiscountCodes::CASES as $case) {
            $kb->addRow(InlineKeyboardButton::make(
                '🎟 '.ResellerDiscountCodes::LABELS[$case].': '.ResellerDiscountCodes::stateLabel($r, $case),
                callback_data: "arescode:{$r->id}:{$case}",
            ));
        }
        $exempt = count(Exemptions::forReseller($r));
        $kb->addRow(InlineKeyboardButton::make(
            '🆓 معافیت از پرداخت ('.($exempt > 0 ? Num::persian((string) $exempt).' از '.Num::persian((string) count(Exemptions::KINDS)) : 'ندارد').')',
            callback_data: "resexm:{$r->id}",
        ));
        if ($r->status === 'active') {
            $kb->addRow(InlineKeyboardButton::make('🚫 تعلیق نماینده', callback_data: "aressuspask:{$r->id}"));
        } elseif ($r->status === 'suspended') {
            $kb->addRow(InlineKeyboardButton::make('♻️ فعال‌سازی مجدد', callback_data: "aresreac:{$r->id}"));
        }
        // Last and on its own row, like every destructive action on this screen; it asks first.
        $kb->addRow(InlineKeyboardButton::make('🗑 حذف نماینده', callback_data: "aresdelask:{$r->id}", style: Ui::DESTRUCTIVE));
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:resellers'));

        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * «🎟 کد تخفیف …» on one reseller: «پیش‌فرض» → «روشن» → «خاموش» → «پیش‌فرض».
     *
     * Effective at once, including on invoices already open: a code applied before the switch went
     * off is taken off when the invoice is paid (DiscountCode::closedFor via scopeRefusal), and its
     * reserved slot goes back to the code.
     */
    public function cycleCodes(BotContext $context, int $resellerId, string $case): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        if (! in_array($case, ResellerDiscountCodes::CASES, true)) {
            $context->bot->answerCallbackQuery(text: 'این دکمه از یک پیام قدیمی است. صفحه را دوباره باز کنید.', show_alert: true);

            return;
        }
        $r = Reseller::where('parent_tenant_id', $context->tenant->id)->find($resellerId);
        if (! $r) {
            $context->bot->answerCallbackQuery(text: 'این نماینده پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $now = ResellerDiscountCodes::cycle($r, $case);
        AuditLog::record($context->tenant->id, 'reseller.discount_codes_set', (int) $context->bot->userId(), $r, [
            'case' => $case, 'override' => $now === null ? 'inherit' : ($now ? 'on' : 'off'),
        ]);
        $context->bot->answerCallbackQuery(text: ResellerDiscountCodes::LABELS[$case].': '.ResellerDiscountCodes::stateLabel($r, $case));
        $this->detail($context, $resellerId);
    }

    public function cycleTier(BotContext $context, int $resellerId): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        if ($r = Reseller::where('parent_tenant_id', $context->tenant->id)->find($resellerId)) {
            $r->update(['tier' => $r->isAdvanced() ? 'normal' : 'advanced']);
            ResellerProgram::markOwnerSet($r, 'tier');
            $context->bot->answerCallbackQuery(text: 'سطح نمایندگی تغییر کرد ✅');
            $this->detail($context, $resellerId);
        } else {
            $context->bot->answerCallbackQuery(text: 'این نماینده پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }
    }

    /** «💲 سطح قیمت» — which of the shop's price levels this reseller buys volume from. */
    public function levelPicker(BotContext $context, int $resellerId): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        $r = Reseller::where('parent_tenant_id', $context->tenant->id)->find($resellerId);
        if (! $r) {
            $context->bot->answerCallbackQuery(text: 'این نماینده پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $levels = ResellerLevel::where('tenant_id', $context->tenant->id)->orderBy('price_per_gb')->orderBy('id')->get();
        $kb = InlineKeyboardMarkup::make();
        foreach ($levels as $level) {
            $kb->addRow(InlineKeyboardButton::make(
                ((int) $r->price_level_id === (int) $level->id ? '✅ ' : '').Ui::label((string) $level->name, 30)
                    .' · هر گیگ '.number_format($level->price_per_gb),
                callback_data: "areslvlset:{$r->id}:{$level->id}",
            ));
        }
        $kb->addRow(InlineKeyboardButton::make(($r->price_level_id ? '' : '✅ ').'➖ بدون سطح (شرایط خود نماینده)', callback_data: "areslvlset:{$r->id}:0"));
        // Making a level is the owner's (catalog) — offered only to an admin who could open that list.
        if ($this->guards->owner($context->tenant, $context->telegramId(), 'catalog')->allowed) {
            $kb->addRow(InlineKeyboardButton::make('💲 مدیریت سطح‌ها', callback_data: 'rlvls'));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "adminres:{$r->id}"));

        $context->bot->editMessageText(
            text: "💲 سطح قیمت این نماینده\n━━━━━━━━━━━━━━\n"
                .($levels->isEmpty()
                    ? 'هنوز سطحی نساخته‌اید. از «💲 مدیریت سطح‌ها» یک سطح با قیمت هر گیگ بسازید.'
                    : "نماینده روی هر سطح، پلن‌های حجمی و حجم دلخواه و حجم اضافه را به «حجم × قیمت هر گیگ» آن سطح می‌خرد (نه بیشتر از قیمت خرده‌فروشی).\n"
                        .'پلن‌هایی که سطح قیمت ندارند (نامحدود، ریست‌دار، مصرفی، آماده) — و همهٔ پلن‌ها برای نماینده‌ی بدون سطح — با درصد تخفیف خودش (یا «🤝 قیمت نماینده»ی پلن) خریده می‌شوند؛ اگر درصد تخفیف ندارد، با قیمت کامل.'),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function setLevel(BotContext $context, int $resellerId, int $levelId): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        $r = Reseller::where('parent_tenant_id', $context->tenant->id)->find($resellerId);
        if (! $r) {
            $context->bot->answerCallbackQuery(text: 'این نماینده پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        // The id comes from callback data: only one of THIS shop's levels, or none.
        $level = $levelId > 0 ? ResellerLevel::where('tenant_id', $context->tenant->id)->find($levelId) : null;
        if ($levelId > 0 && ! $level) {
            $context->bot->answerCallbackQuery(text: 'این سطح پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
            $this->levelPicker($context, $resellerId);

            return;
        }

        $from = $r->priceLevel?->name;
        $r->update(['price_level_id' => $level?->id]);
        AuditLog::record($context->tenant->id, 'reseller.price_level_set', (int) $context->bot->userId(), $r, [
            'from' => $from,
            'to' => $level?->name,
            'price_per_gb' => $level?->price_per_gb,
        ]);
        $context->bot->answerCallbackQuery(text: $level ? 'سطح «'.$level->name.'» ثبت شد ✅' : 'سطح برداشته شد ✅');
        $this->detail($context, $resellerId);
    }

    public function cycleExpiry(BotContext $context, int $resellerId, int $days): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        if ($r = Reseller::where('parent_tenant_id', $context->tenant->id)->find($resellerId)) {
            if ($days <= 0) {
                $r->update(['expires_at' => null]);
                $context->bot->answerCallbackQuery(text: 'انقضا برداشته شد.');
            } else {
                $base = ($r->expires_at && $r->expires_at->isFuture()) ? $r->expires_at : now();
                $r->update(['expires_at' => $base->copy()->addDays($days)]);
                $context->bot->answerCallbackQuery(text: "+{$days} روز به نمایندگی افزوده شد ✅");
            }
            $this->detail($context, $resellerId);
        } else {
            $context->bot->answerCallbackQuery(text: 'این نماینده پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }
    }

    public function askField(BotContext $context, string $key, int $resellerId): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        if (! in_array($key, ['ceiling', 'min', 'maxbots', 'disc'], true)) {
            $context->bot->answerCallbackQuery();

            return;
        }
        $u = $context->user();
        $u->update(['meta' => array_merge($u->meta ?? [], ['awaiting' => "aresfield:{$key}:{$resellerId}"])]);
        $label = match ($key) {
            'ceiling' => 'سقف بدهی (تومان) — نماینده N2 تا این مقدار می‌تواند منفی شود',
            'maxbots' => 'سقف تعداد ربات (۰ تا '.Reseller::MAX_BOTS_CAP.') — ربات‌های فعلی حذف نمی‌شوند، فقط ربات تازه اضافه نمی‌شود',
            'disc' => 'درصد تخفیف (۰ تا '.Num::persian((string) ResellerProgram::MAX_DISCOUNT).'، مثلاً ۱۲ یا ۱۲٫۵) — ۰ یعنی بدون تخفیف: قیمت کامل، حتی روی پلن‌های «🤝 قیمت نماینده»',
            default => 'کف خرید ماهانه (تومان)',
        };
        $context->bot->editMessageText(text: "مقدار «{$label}» را بفرستید:", reply_markup: $this->cancelRow(false));
        $context->bot->answerCallbackQuery();
    }

    public function saveField(BotContext $context, BotUser $admin, string $payload, string $value): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'users')) {
            return;
        }
        [$key, $id] = array_pad(explode(':', $payload, 2), 2, null);
        $r = Reseller::where('parent_tenant_id', $context->tenant->id)->find((int) $id);
        if (! $r) {
            $context->bot->sendMessage(
                text: 'این نماینده پیدا نشد؛ ممکن است حذف شده باشد.',
                reply_markup: $this->backTo('admin:resellers'),
            );

            return;
        }
        if ($key === 'disc') {
            // A percent can be fractional («۱۲٫۵»), which the digit filter below would read as 125 —
            // and may carry its sign, «۱۲٫۵٪» or «٪۱۲», the way a percent is written.
            $percent = Num::decimalOrNull((string) preg_replace('/^\s*[%٪]\s*|\s*[%٪]\s*$/u', '', $value));
            if ($percent === null || $percent > ResellerProgram::MAX_DISCOUNT) {
                $this->reask($context, $admin, "aresfield:disc:{$r->id}", '❌ فقط یک عدد بین ۰ تا '.Num::persian((string) ResellerProgram::MAX_DISCOUNT).' بفرستید (مثلاً ۱۲ یا ۱۲٫۵):');

                return;
            }
            // The column keeps two decimals, so the reply is about what was KEPT: «0.004» is stored
            // as 0, which is «removed» — it used to reply «تخفیف این نماینده ندارد شد».
            $percent = round($percent, 2);
            $this->applyDiscount($context, $r, $percent, (int) $admin->telegram_id);
            $context->bot->sendMessage(
                text: $percent > 0 ? '✅ تخفیف این نماینده '.$r->discountLabel().' شد.' : '✅ تخفیف این نماینده برداشته شد.',
                reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "adminres:{$r->id}")),
            );

            return;
        }
        $digits = (string) preg_replace('/\D+/', '', Num::normalize($value));
        // A bot count is whole: «2.5» through the digit filter was twenty-five (capped to the
        // maximum) and «-3» three.
        if ($key === 'maxbots' && Num::wholeOrNull($value) === null) {
            $digits = '';
        }
        if ($digits === '' && $key === 'maxbots') {
            // «دو» or a stray word used to save 0 — for the bot cap, that silently locked the reseller
            // out of adding any bot. Ask again instead. (The ceiling and the monthly floor keep
            // failing to 0 on purpose — see NumericInputSweepTest.)
            $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => "aresfield:{$key}:{$r->id}"])]);
            $context->bot->sendMessage(text: '❌ فقط عدد بفرستید (مثلاً ۲):', reply_markup: $this->cancelRow(false));

            return;
        }
        $num = max(0, (int) $digits);
        if ($key === 'maxbots') {
            $num = min($num, Reseller::MAX_BOTS_CAP);
            AuditLog::record($context->tenant->id, 'reseller.max_bots_set', (int) $admin->telegram_id, $r, ['max_bots' => $num]);
        }
        $column = match ($key) {
            'ceiling' => 'credit_ceiling',
            'maxbots' => 'max_bots',
            default => 'monthly_min',
        };
        $r->update([$column => $num]);
        ResellerProgram::markOwnerSet($r, $column);
        $context->bot->sendMessage(text: '✅ ذخیره شد.', reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "adminres:{$id}")));
    }

    public function panels(BotContext $context, int $resellerId): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        $r = Reseller::where('parent_tenant_id', $context->tenant->id)->find($resellerId);
        if (! $r) {
            $context->bot->answerCallbackQuery(text: 'این نماینده پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $hidden = ResellerProgram::hiddenPanelsOf($r);
        $panels = $context->tenant->panels()->orderBy('name')->get();

        $kb = InlineKeyboardMarkup::make();
        foreach ($panels as $p) {
            $on = ! in_array($p->id, $hidden, true);
            $kb->addRow(InlineKeyboardButton::make(($on ? '🟢' : '🔴')." {$p->name}", callback_data: "arespaneltog:{$r->id}:{$p->id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "adminres:{$r->id}"));

        $context->bot->editMessageText(
            text: "🔐 پنل‌های مجاز برای این نماینده\n🟢 = نمایش داده می‌شود · 🔴 = مخفی\nروی هر پنل بزنید تا تغییر کند:",
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function togglePanel(BotContext $context, int $resellerId, int $panelId): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        $r = Reseller::where('parent_tenant_id', $context->tenant->id)->find($resellerId);
        if (! $r || ! $context->tenant->panels()->whereKey($panelId)->exists()) {
            $context->bot->answerCallbackQuery(text: 'نامعتبر.', show_alert: true);

            return;
        }
        $hidden = ResellerProgram::hiddenPanelsOf($r);
        if (in_array($panelId, $hidden, true)) {
            $hidden = array_values(array_diff($hidden, [$panelId]));
        } else {
            $hidden[] = $panelId;
        }
        $r->update(['limits' => array_merge(ResellerProgram::limitsOf($r), ['hidden_panels' => $hidden])]);
        $context->bot->answerCallbackQuery(text: 'به‌روزرسانی شد ✅');
        $this->panels($context, $resellerId);
    }

    public function askDiscount(BotContext $context, int $resellerId, int $pct): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        if ($r = Reseller::where('parent_tenant_id', $context->tenant->id)->find($resellerId)) {
            $pct = max(0, min(ResellerProgram::MAX_DISCOUNT, $pct));
            $this->applyDiscount($context, $r, $pct, (int) $context->bot->userId());
            $context->bot->answerCallbackQuery(text: $pct > 0 ? "تخفیف {$pct}٪ تنظیم شد ✅" : 'تخفیف این نماینده برداشته شد ✅');
            $this->detail($context, $resellerId);
        } else {
            $context->bot->answerCallbackQuery(text: 'این نماینده پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }
    }

    /**
     * Set one reseller's purchase discount — 0 removes it.
     *
     * The percent lives on the reseller's own row and nowhere else: «⚙️ تنظیمات نمایندگی» only
     * decides what a NEW reseller starts with (ResellerProgram::activate), and every price path reads
     * this column directly. So 0 here is final — nothing re-applies the shop default later — and the
     * next quote on any rail is at the reseller's full price.
     *
     * Final on a PENDING application too: set on the card while it waits, it is marked as the
     * owner's (ResellerProgram::markOwnerSet), and approval keeps it instead of the programme default.
     */
    private function applyDiscount(BotContext $context, Reseller $r, float|int $percent, int $adminTelegramId): void
    {
        $from = (float) $r->discount_percent;
        $percent = round((float) $percent, 2);
        $r->update(['discount_percent' => $percent]);
        ResellerProgram::markOwnerSet($r, 'discount_percent');
        AuditLog::record($context->tenant->id, $percent > 0 ? 'reseller.discount_set' : 'reseller.discount_removed', $adminTelegramId, $r, [
            'discount_percent' => $percent, 'from' => $from,
        ]);
    }

    /**
     * With no percent this reseller pays the full price on plans with a fixed «🤝 قیمت نماینده» too
     * (PricingService::wholesale) — the owner's rule. Said on the card wherever such plans exist,
     * because the plan's own card still shows that fixed price, and that one is for resellers WITH
     * terms.
     *
     * On a «💲 سطح قیمت» that is true only of the plans the level cannot price (unlimited, resetting,
     * metered, ready-made): the volume plans are at the level's price whatever their percent. «قیمت
     * کامل» across the board told the owner a level reseller paid list for plans they did not.
     */
    private function fixedPriceNote(BotContext $context, Reseller $r): string
    {
        if ($r->hasDiscount()) {
            return '';
        }
        $fixed = Plan::where('tenant_id', $context->tenant->id)->where('is_active', true)->whereNotNull('price_reseller')->get();
        $perGb = $r->levelPerGb();

        if ($perGb === null) {
            return $fixed->isNotEmpty()
                ? '   ↳ قیمت کامل؛ حتی روی '.Num::persian((string) $fixed->count())." پلنی که «🤝 قیمت نماینده» ثابت دارد.\n"
                : '';
        }

        $unpriced = $fixed->filter(fn (Plan $p) => PricingService::levelPriceAt($p, $perGb) === null)->count();

        return '   ↳ پلن‌های حجمی با قیمت سطح؛ بقیه (نامحدود، ریست‌دار، مصرفی، آماده) با قیمت کامل'
            .($unpriced > 0 ? '، حتی روی '.Num::persian((string) $unpriced).' پلنی که «🤝 قیمت نماینده» ثابت دارد' : '')
            .".\n";
    }

    public function askCredit(BotContext $context, int $resellerId, int $amount): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        if ($r = Reseller::where('parent_tenant_id', $context->tenant->id)->find($resellerId)) {
            $r->adjustCredit($amount, 'تنظیم اعتبار توسط مدیر');
            AuditLog::record($context->tenant->id, 'reseller.credit_added', (int) $context->bot->userId(), $r, ['amount' => $amount]);
            $context->bot->answerCallbackQuery(text: 'اعتبار افزوده شد ✅');
            $this->detail($context, $resellerId);
        } else {
            $context->bot->answerCallbackQuery(text: 'این نماینده پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }
    }

    // ── «➖ کسر از اعتبار» ──────────────────────────────────────────────
    //
    // The twin of «➕ … اعتبار» above, but typed rather than preset: a correction is whatever it is.
    // Two steps (how much, then why — the reason goes on the ledger line and to the reseller), then a
    // confirmation that carries the figure in its callback, like «✅ حذف و بخشیدن … بدهی».

    /** Step 1 of 2 — how much. Refused up front when there is nothing to take. */
    public function askDebit(BotContext $context, int $resellerId): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        $r = Reseller::where('parent_tenant_id', $context->tenant->id)->find($resellerId);
        if (! $r) {
            $context->bot->answerCallbackQuery(text: 'این نماینده پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        if ((int) $r->credit <= 0) {
            $context->bot->answerCallbackQuery(text: 'اعتباری برای کسر ندارد — اعتبار فعلی: '.Ui::toman((int) $r->credit).'.', show_alert: true);

            return;
        }

        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], [self::DEBIT => ['reseller_id' => $r->id], 'step_trail' => []])]);
        $this->ask($context, $admin, "aresdebamt:{$r->id}", Ui::screen('➖ کسر از اعتبار نماینده',
            Ui::field('👤', 'نماینده', $this->debitName($r)),
            Ui::field('💳', 'اعتبار فعلی', Ui::toman((int) $r->credit)),
            '',
            'مبلغ کسر را به تومان بفرستید (حداکثر '.Ui::toman((int) $r->credit).'):',
        ), 1, 2, edit: true);
    }

    /** TextRouter: 'aresdebamt' => KEYED_INT. */
    public function saveDebitAmount(BotContext $context, BotUser $admin, int $resellerId, string $value): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'users') || ! ($r = $this->debitTarget($context, $admin, $resellerId))) {
            return;
        }
        $credit = (int) $r->credit;
        if ($credit <= 0) {
            $this->wizard->clear($admin);
            $context->bot->sendMessage(text: '❌ اعتبار این نماینده در این فاصله به '.Ui::toman($credit).' رسید و چیزی برای کسر نمانده.', reply_markup: $this->backTo("adminres:{$r->id}", '🔙 بازگشت'));

            return;
        }
        // Whole toman only: intOrNull() would read «۱٫۵ میلیون» as fifteen and «-50000» as fifty
        // thousand. «تومان» after the number is the one word let through.
        $amount = Num::whole((string) preg_replace('/\s*(تومان|ت)$/u', '', $value));
        if ($amount === null || $amount <= 0) {
            $this->reask($context, $admin, "aresdebamt:{$r->id}", '❌ فقط مبلغ را به تومان و با رقم بفرستید (مثلاً ۵۰۰۰۰):');

            return;
        }
        if ($amount > $credit) {
            $this->reask($context, $admin, "aresdebamt:{$r->id}", '❌ این مبلغ از اعتبار نماینده بیشتر است. حداکثر '.Ui::toman($credit).' را می‌توانید کسر کنید:');

            return;
        }

        $admin->update(['meta' => array_merge($admin->meta ?? [], [self::DEBIT => ['reseller_id' => $r->id, 'amount' => $amount]])]);
        $this->ask($context, $admin, "aresdebnote:{$r->id}", Ui::screen('➖ کسر از اعتبار نماینده',
            Ui::field('💸', 'مبلغ کسر', Ui::toman($amount)),
            '',
            'دلیل کسر را بنویسید — در دفتر اعتبار ثبت و برای نماینده فرستاده می‌شود:',
        ), 2, 2, extraRows: [[InlineKeyboardButton::make('⏭ بدون توضیح', callback_data: "aresdebskip:{$r->id}")]]);
    }

    /** TextRouter: 'aresdebnote' => KEYED_INT. */
    public function saveDebitNote(BotContext $context, BotUser $admin, int $resellerId, string $note): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'users') || ! ($r = $this->debitTarget($context, $admin, $resellerId))) {
            return;
        }
        // The ledger's description column is 255 wide, and it carries a prefix.
        $note = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $note)), 0, 200);
        $this->showDebitConfirm($context, $admin, $r, $note === '' ? null : $note, edit: false);
    }

    /**
     * «⏭ بدون توضیح» on step 2 — only while step 2 is the one waiting.
     *
     * The button stays on the prompt after a reason is typed, and the confirmation that reason
     * produced is already below it with nothing armed. A tap on the old button used to redraw the
     * confirmation with no reason, and the typed one never reached the ledger or the reseller.
     */
    public function skipDebitNote(BotContext $context, int $resellerId): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        $admin = $context->user();
        if (! ($r = $this->debitTarget($context, $admin, $resellerId, fromTap: true))) {
            return;
        }
        if (($admin->meta['awaiting'] ?? null) !== "aresdebnote:{$resellerId}") {
            $typed = $admin->meta[self::DEBIT]['note'] ?? null;
            $context->bot->answerCallbackQuery(
                text: 'این دکمه از یک پیام قدیمی است'.(is_string($typed) && $typed !== '' ? '؛ توضیحی که نوشتید ثبت شده است' : '').' — از پیام تأیید ادامه دهید.',
                show_alert: true,
            );

            return;
        }
        $this->showDebitConfirm($context, $admin, $r, null, edit: true);
        $context->bot->answerCallbackQuery();
    }

    /**
     * «✅ تأیید و کسر» — the figure is the one in the callback, the reason the one in the bag, and the
     * two must agree with what this admin's wizard holds. The bag is claimed under the admin's row
     * lock before any money moves, so a double tap deducts once; the balance is checked again under
     * the reseller's lock (Reseller::deductCredit), so a sale in between cannot be overdrawn.
     */
    public function confirmDebit(BotContext $context, int $resellerId, int $amount): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        $admin = $context->user();
        $bag = DB::transaction(function () use ($admin): mixed {
            $locked = BotUser::whereKey($admin->id)->lockForUpdate()->first();
            $bag = $locked?->meta[self::DEBIT] ?? null;
            if ($locked !== null && $bag !== null) {
                $this->wizard->clear($locked);
            }

            return $bag;
        });
        if (! is_array($bag) || (int) ($bag['reseller_id'] ?? 0) !== $resellerId || (int) ($bag['amount'] ?? 0) !== $amount || $amount <= 0) {
            $context->bot->answerCallbackQuery(text: 'این تأیید از یک پیام قدیمی است. اگر هنوز لازم است، دوباره «➖ کسر از اعتبار» را بزنید.', show_alert: true);

            return;
        }
        $r = Reseller::where('parent_tenant_id', $context->tenant->id)->with('botUser')->find($resellerId);
        if (! $r) {
            $context->bot->answerCallbackQuery(text: 'این نماینده پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $note = is_string($bag['note'] ?? null) && $bag['note'] !== '' ? $bag['note'] : null;
        if (! $r->deductCredit($amount, 'کسر اعتبار توسط مدیر'.($note !== null ? ': '.$note : ''))) {
            $context->bot->answerCallbackQuery(
                text: 'اعتبار نماینده الان '.Ui::toman((int) $r->credit).' است و این مبلغ را پوشش نمی‌دهد؛ چیزی کسر نشد.',
                show_alert: true,
            );
            $this->detail($context, $resellerId);

            return;
        }

        AuditLog::record($context->tenant->id, 'reseller.credit_deducted', (int) $context->bot->userId(), $r, [
            'amount' => $amount, 'balance_after' => (int) $r->credit, 'note' => $note,
        ]);
        BotHandlers::tellUserFrom($context->bot, $r->botUser, $r->debitNotice($amount, $note));

        $context->bot->answerCallbackQuery(text: Ui::toman($amount).' از اعتبار کسر شد ✅');
        $this->detail($context, $resellerId);
    }

    /** The summary under «✅ تأیید و کسر»: who, how much, the balance before and after, and why. */
    private function showDebitConfirm(BotContext $context, BotUser $admin, Reseller $r, ?string $note, bool $edit): void
    {
        $amount = (int) ($admin->meta[self::DEBIT]['amount'] ?? 0);
        if ($amount <= 0) {
            $this->wizard->clear($admin);
            $context->bot->sendMessage(text: 'این مرحله از یک پیام قدیمی است. دوباره «➖ کسر از اعتبار» را بزنید.', reply_markup: $this->backTo("adminres:{$r->id}", '🔙 بازگشت'));

            return;
        }
        $this->wizard->disarm($admin);
        $admin->update(['meta' => array_merge($admin->meta ?? [], [self::DEBIT => ['reseller_id' => $r->id, 'amount' => $amount, 'note' => $note]])]);

        $text = Ui::screen('➖ کسر از اعتبار — تأیید',
            Ui::field('👤', 'نماینده', $this->debitName($r)),
            Ui::field('💸', 'مبلغ کسر', Ui::toman($amount)),
            Ui::field('💳', 'اعتبار', Ui::toman((int) $r->credit).' ← '.Ui::toman((int) $r->credit - $amount)),
            Ui::field('📝', 'توضیح', $note ?? 'بدون توضیح'),
            '',
            'در دفتر اعتبار نماینده «تعدیل» ثبت می‌شود و پیامی برایش فرستاده می‌شود.',
        );
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✅ تأیید و کسر '.Ui::toman($amount), callback_data: "aresdebok:{$r->id}:{$amount}", style: Ui::DESTRUCTIVE))
            ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'cancel'));

        $edit
            ? $context->bot->editMessageText(text: $text, reply_markup: $kb)
            : $context->bot->sendMessage(text: $text, reply_markup: $kb);
    }

    /**
     * The reseller a typed «➖ کسر از اعتبار» answer is about: this shop's, and the one THIS admin's
     * wizard was opened on — a step armed for one reseller never lands on another.
     */
    private function debitTarget(BotContext $context, BotUser $admin, int $resellerId, bool $fromTap = false): ?Reseller
    {
        $bag = $admin->meta[self::DEBIT] ?? null;
        $r = is_array($bag) && (int) ($bag['reseller_id'] ?? 0) === $resellerId
            ? Reseller::where('parent_tenant_id', $context->tenant->id)->find($resellerId)
            : null;
        if ($r !== null) {
            return $r;
        }

        $this->wizard->clear($admin);
        $fromTap
            ? $context->bot->answerCallbackQuery(text: 'این مرحله از یک پیام قدیمی است. دوباره «➖ کسر از اعتبار» را بزنید.', show_alert: true)
            : $context->bot->sendMessage(text: 'این نماینده پیدا نشد یا این مرحله قدیمی است. دوباره «➖ کسر از اعتبار» را بزنید.', reply_markup: $this->backTo('admin:resellers'));

        return null;
    }

    private function debitName(Reseller $r): string
    {
        return Ui::label((string) ($r->botUser?->first_name ?: $r->botUser?->telegram_id), 32);
    }

    public function confirmSuspend(BotContext $context, int $resellerId): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✅ بله، تعلیق کن', callback_data: "aressusp:{$resellerId}"))
            ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "adminres:{$resellerId}"));
        $context->bot->editMessageText(
            text: "⚠️ تعلیق نماینده\n\nهمهٔ ربات‌های اختصاصی این نماینده هم غیرفعال می‌شوند و نقش او به «مشتری» تغییر می‌کند. مطمئنید؟",
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function reactivate(BotContext $context, int $resellerId): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        if ($r = Reseller::where('parent_tenant_id', $context->tenant->id)->find($resellerId)) {
            $r->update(['status' => 'active']);
            $r->botUser?->forceFill(['role' => 'reseller'])->save();
            // Back come the bots that were running before — not one disabled on its own or paused.
            $r->syncBotStatuses();
            AuditLog::record($context->tenant->id, 'reseller.reactivated', (int) $context->bot->userId(), $r);
            $context->bot->answerCallbackQuery(text: 'نماینده فعال شد ✅');
            $this->detail($context, $resellerId);
        } else {
            $context->bot->answerCallbackQuery(text: 'این نماینده پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }
    }

    public function suspend(BotContext $context, int $resellerId): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        if ($r = Reseller::where('parent_tenant_id', $context->tenant->id)->find($resellerId)) {
            $r->update(['status' => 'suspended']);
            $r->botUser?->forceFill(['role' => 'customer'])->save();
            // Cascade: freeze every white-label bot they run so none can keep selling on the
            // parent's panels while suspended.
            $r->syncBotStatuses();
            AuditLog::record($context->tenant->id, 'reseller.suspended', (int) $context->bot->userId(), $r);
            $context->bot->answerCallbackQuery(text: 'نماینده تعلیق شد.');
            $this->detail($context, $resellerId);
        } else {
            $context->bot->answerCallbackQuery(text: 'این نماینده پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }
    }

    /** A list row's marker and word: 🟢 فعال · ⏳ در انتظار · ⌛ منقضی · 🔴 تعلیق. @return array{0:string,1:string} */
    private static function statusMark(Reseller $r): array
    {
        return match (true) {
            $r->status === 'active' && $r->isExpired() => ['⌛', 'منقضی'],
            $r->status === 'active' => ['🟢', 'فعال'],
            $r->status === 'pending' => ['⏳', 'در انتظار تأیید'],
            $r->status === 'suspended' => ['🔴', 'تعلیق'],
            default => ['⚪️', Ui::resellerStatus((string) $r->status)],
        };
    }

    // ── «🗑 حذف نماینده» ─────────────────────────────────────────────────

    /**
     * The confirmation: what removing this reseller does, in numbers, before anything happens.
     *
     * Owner-only — it moves money and switches off shops. Everything the owner needs to decide is on
     * this one screen: the credit that moves to the person's wallet or the debt that must be written
     * off, the bots that stop, and the customers and services that stay. See ResellerRemoval.
     */
    public function confirmDelete(BotContext $context, int $resellerId): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $r = Reseller::where('parent_tenant_id', $context->tenant->id)->with('botUser')->find($resellerId);
        if (! $r) {
            $context->bot->answerCallbackQuery(text: 'این نماینده پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $s = ResellerRemoval::summary($r);
        $name = Ui::label((string) ($r->botUser?->first_name ?: $r->botUser?->telegram_id), 32);
        $money = match (true) {
            $s['credit'] > 0 => '💳 اعتبار باقی‌مانده: '.Ui::toman($s['credit']).' — به کیف پول خود او در همین ربات منتقل می‌شود.',
            $s['credit'] < 0 => '🧾 بدهی: '.Ui::toman(-$s['credit']).' — حذف فقط با بخشیدن این بدهی ممکن است و در دفتر اعتبار نماینده «بخشودگی بدهی» ثبت می‌شود.',
            default => '💳 اعتبار: ۰ — تسویه‌ای لازم نیست.',
        };

        $lines = [
            '🗑 حذف نماینده — '.$name,
            Ui::RULE,
            $money,
            '🤖 ربات‌ها: '.Num::persian((string) $s['bots']).' ربات فعال'
                .($s['bots_removed'] > 0 ? ' (+'.Num::persian((string) $s['bots_removed']).' حذف‌شده)' : '')
                .($s['bots'] > 0 ? ' — معلق می‌شوند، حذف نمی‌شوند.' : ''),
            '👥 مشتریان ربات‌هایش: '.Num::persian((string) $s['customers'])
                .' · 📦 سرویس‌ها: '.Num::persian((string) $s['services'])
                .' ('.Num::persian((string) $s['active_services']).' فعال)',
            '   اطلاعات مشتریان و سرویس‌ها پاک نمی‌شود و سرویس‌ها روی سرورها تا پایان مدت کار می‌کنند.',
            '👤 خود او مشتری عادی همین ربات می‌شود؛ قیمت نمایندگی، اعتبار و ورود به پنل وب/API قطع می‌شود.',
            '📜 دفتر اعتبار و سفارش‌های گذشته نگه داشته می‌شود و بعداً می‌توانید دوباره او را نماینده کنید (از صفر).',
        ];

        $kb = InlineKeyboardMarkup::make();
        if ($s['credit'] < 0) {
            // The figure rides in the callback: a write-off of a debt that has grown since this screen
            // was drawn must be refused, not granted at the new size.
            $kb->addRow(InlineKeyboardButton::make(
                '✅ حذف و بخشیدن '.Ui::toman(-$s['credit']).' بدهی',
                callback_data: "aresdelwo:{$r->id}:".(-$s['credit']),
                style: Ui::DESTRUCTIVE,
            ));
        } else {
            $kb->addRow(InlineKeyboardButton::make('✅ بله، نماینده را حذف کن', callback_data: "aresdelok:{$r->id}", style: Ui::DESTRUCTIVE));
        }
        $kb->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "adminres:{$r->id}"));

        $context->bot->editMessageText(text: implode("\n", $lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * Carry out the removal — `$writeOff` is the debt figure the owner confirmed, or null.
     *
     * Every refusal is decided inside ResellerRemoval under the row lock, so a stale button (a
     * reseller already removed, or one whose debt appeared or changed since the screen was drawn)
     * lands on a fresh screen instead of acting on old numbers.
     */
    public function delete(BotContext $context, int $resellerId, ?int $writeOff = null): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        // Writing off money is a finance decision as well as a people one.
        if ($writeOff !== null && ! $this->requireOwner($context, 'finance')) {
            return;
        }

        $r = Reseller::where('parent_tenant_id', $context->tenant->id)->with('botUser')->find($resellerId);
        $person = $r?->botUser;
        $done = ResellerRemoval::remove($context->tenant, $resellerId, $writeOff);

        if ($done['status'] === ResellerRemoval::GONE) {
            $context->bot->answerCallbackQuery(text: 'این نماینده پیدا نشد؛ ممکن است قبلاً حذف شده باشد.', show_alert: true);
            $this->index($context);

            return;
        }
        if ($done['status'] === ResellerRemoval::DEBT) {
            $context->bot->answerCallbackQuery(
                text: 'این نماینده '.Ui::toman($done['debt']).' بدهی دارد و مبلغ آن با صفحهٔ قبل فرق می‌کند یا بخشیده نشده. صفحه را دوباره ببینید.',
                show_alert: true,
            );
            $this->confirmDelete($context, $resellerId);

            return;
        }

        // A pending application deleted from the list is no longer waiting: its file closes with it.
        if ($r?->status === 'pending') {
            ResellerApplications::settleFor($r, ResellerApplication::WITHDRAWN, (int) $context->bot->userId());
        }

        AuditLog::record($context->tenant->id, 'reseller.deleted', (int) $context->bot->userId(), $r, [
            'telegram_id' => $person?->telegram_id,
            'credit_moved_to_wallet' => $done['moved'],
            'debt_written_off' => $done['written_off'],
            'bots_suspended' => $done['bots'],
        ]);

        if ($person) {
            BotHandlers::tellUserFrom($context->bot, $person, '🤝 همکاری نمایندگی شما با این فروشگاه پایان یافت و حساب شما به حساب مشتری عادی برگشت.'
                .($done['moved'] > 0 ? "\n💳 ".Ui::toman($done['moved']).' اعتبار باقی‌ماندهٔ نمایندگی به کیف پول شما منتقل شد.' : '')
                .($done['bots'] !== [] ? "\n🤖 ربات‌های نمایندگی شما متوقف شدند." : ''));
        }

        $context->bot->answerCallbackQuery(text: 'نماینده حذف شد 🗑');
        $this->index($context);
    }

    /**
     * «✅ تأیید» / «❌ رد» on a pending reseller's card, and on alerts sent before applications had
     * a file. Both go through the application now (ResellerApplications): approval closes its file
     * and its conversation, and a refusal asks the reason and the way back like the file's own ❌.
     */
    public function decide(BotContext $context, int $resellerId, bool $approve): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }

        $reseller = Reseller::where('parent_tenant_id', $context->tenant->id)->find($resellerId);
        $app = $reseller ? ResellerApplications::forPendingReseller($reseller) : null;

        if (! $app) {
            $context->bot->answerCallbackQuery(text: 'نامعتبر یا قبلاً بررسی شده.', show_alert: true);

            return;
        }

        if (! $approve) {
            app(ResellerApplicationScreen::class)->askReason($context, (int) $app->id);

            return;
        }

        // The shop's defaults for a new reseller («⚙️ تنظیمات نمایندگی»), through the same activate()
        // «➕ افزودن نماینده» uses — keeping any term the owner set on this card while it waited.
        if ($refusal = ResellerApplications::approve($context->bot, $app, $context->telegramId())) {
            $context->bot->answerCallbackQuery(text: $refusal, show_alert: true);

            return;
        }
        $context->bot->answerCallbackQuery(text: 'تأیید شد ✅');
        CustomerNotice::editReview($context->bot, '✅ نماینده تأیید شد.');
    }

    // ── A reseller's bots, from the parent admin's side ─────────────────

    /**
     * «🤖 ربات‌های نماینده» — every bot the reseller runs with its state. No ➕ here on purpose: a bot
     * is made from a token only its owner holds, so adding is the reseller's own button; the admin's
     * levers are the per-bot switch and the «🔢 سقف ربات» that caps how many they may add.
     */
    public function bots(BotContext $context, int $resellerId): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        $r = Reseller::where('parent_tenant_id', $context->tenant->id)->find($resellerId);
        if (! $r) {
            $context->bot->answerCallbackQuery(text: 'این نماینده پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $bots = $r->liveBots()->orderBy('id')->get();
        $removed = $r->bots()->whereNotNull('removed_at')->count();
        $lines = [
            '🤖 ربات‌های نماینده',
            '━━━━━━━━━━━━━━',
            '📦 '.$bots->count().' از '.$r->maxBots().' ربات'.($removed > 0 ? " · 🗑 {$removed} حذف‌شده" : ''),
            '',
            $bots->isEmpty()
                ? 'این نماینده هنوز رباتی نساخته است.'
                : '✅ فعال · ⏸ متوقف‌شده توسط نماینده · ⛔ غیرفعال‌شده توسط شما · 🔒 نمایندگی تعلیق است',
        ];

        $kb = InlineKeyboardMarkup::make();
        foreach ($bots as $bot) {
            $kb->addRow(
                InlineKeyboardButton::make(ResellerBotState::row($bot, $r), callback_data: "aresbot:{$bot->id}"),
                $bot->isAdminDisabled()
                    ? InlineKeyboardButton::make('✅ فعال‌سازی', callback_data: "aresboton:{$bot->id}")
                    : InlineKeyboardButton::make('⛔ غیرفعال', callback_data: "aresbotoff:{$bot->id}"),
            );
        }
        $kb->addRow(InlineKeyboardButton::make('🔢 سقف ربات: '.$r->maxBots(), callback_data: "aresmaxbots:{$r->id}"));
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "adminres:{$r->id}"));

        $context->bot->editMessageText(text: implode("\n", $lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function botDetail(BotContext $context, int $botId): void
    {
        [$r, $bot] = $this->resellerBot($context, $botId);
        if (! $bot) {
            return;
        }

        $state = $bot->resellerBotState($r);
        $customers = BotUser::acrossTenants()->where('tenant_id', $bot->id)->count();
        $sales = Order::acrossTenants()->where('tenant_id', $bot->id)->sales()->count();
        $text = '🤖 '.($bot->bot_username ? '@'.$bot->bot_username : '#'.$bot->id)."\n━━━━━━━━━━━━━━\n"
            .'🏷 نام فروشگاه: '.$bot->brandName()."\n"
            .'وضعیت: '.ResellerBotState::icon($state).' '.ResellerBotState::label($state)."\n"
            .'👥 مشتریان: '.number_format($customers).' · 🛒 فروش موفق: '.number_format($sales)
            .($bot->isAdminDisabled() ? "\n\nنماینده نمی‌تواند این ربات را خودش دوباره فعال کند." : '');

        $kb = InlineKeyboardMarkup::make()->addRow($bot->isAdminDisabled()
            ? InlineKeyboardButton::make('✅ فعال‌سازی ربات', callback_data: "aresboton:{$bot->id}")
            : InlineKeyboardButton::make('⛔ غیرفعال‌سازی ربات', callback_data: "aresbotoff:{$bot->id}"));
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "aresbots:{$r->id}"));

        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** Disabling stops a live shop mid-trade, so — like suspending the reseller — it asks first. */
    public function confirmDisableBot(BotContext $context, int $botId): void
    {
        [$r, $bot] = $this->resellerBot($context, $botId);
        if (! $bot) {
            return;
        }
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✅ بله، غیرفعال کن', callback_data: "aresbotoffok:{$bot->id}"))
            ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "aresbot:{$bot->id}"));
        $context->bot->editMessageText(
            text: '⚠️ غیرفعال‌سازی ربات '.ResellerBotState::row($bot, $r)."\n\n"
                ."این ربات دیگر به مشتریان جواب نمی‌دهد و نماینده نمی‌تواند خودش آن را فعال کند.\n"
                .'بقیهٔ ربات‌ها و خود نمایندگی فعال می‌مانند. مطمئنید؟',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function disableBot(BotContext $context, int $botId): void
    {
        $this->setBotDisabled($context, $botId, true);
    }

    public function enableBot(BotContext $context, int $botId): void
    {
        $this->setBotDisabled($context, $botId, false);
    }

    private function setBotDisabled(BotContext $context, int $botId, bool $disable): void
    {
        [$r, $bot] = $this->resellerBot($context, $botId);
        if (! $bot) {
            return;
        }

        $bot->forceFill(['admin_disabled_at' => $disable ? now() : null])->save();
        // Derived, so enabling here brings the bot back only if the reseller has not paused it and
        // the reseller themselves is not suspended.
        $bot->syncResellerBotStatus($r);
        AuditLog::record($context->tenant->id, $disable ? 'reseller.bot_disabled' : 'reseller.bot_enabled', (int) $context->bot->userId(), $bot);

        $name = $bot->bot_username ? '@'.$bot->bot_username : $bot->brandName();
        // Lifting the admin's switch does not by itself start the bot — the reseller may have paused
        // it, or the reseller may be suspended. Say what it is now.
        $state = $bot->resellerBotState($r);
        $still = $disable || $state === 'active' ? '' : ' (وضعیت فعلی: '.ResellerBotState::label($state).')';
        BotHandlers::tellUserFrom($context->bot, $r->botUser, $disable
            ? "⛔ ربات {$name} توسط مدیر فروشگاه غیرفعال شد. برای پیگیری با پشتیبانی در تماس باشید."
            : ($still === '' ? "✅ ربات {$name} توسط مدیر فروشگاه دوباره فعال شد." : "✅ مدیر فروشگاه غیرفعال‌سازی ربات {$name} را برداشت{$still}."));

        $context->bot->answerCallbackQuery(text: $disable ? 'ربات غیرفعال شد ⛔' : ($still === '' ? 'ربات فعال شد ✅' : 'غیرفعال‌سازی برداشته شد'.$still));
        $this->botDetail($context, $bot->id);
    }

    /**
     * A reseller bot hanging off THIS shop, with its owner — or an alert and nulls. Both halves are
     * checked: the bot's parent is this shop, and its reseller is one of this shop's resellers.
     *
     * @return array{0: ?Reseller, 1: ?Tenant}
     */
    private function resellerBot(BotContext $context, int $botId): array
    {
        if (! $this->requireAdmin($context, 'users')) {
            return [null, null];
        }
        $bot = Tenant::where('type', 'reseller')->where('parent_tenant_id', $context->tenant->id)->find($botId);
        $r = $bot ? Reseller::owning($bot) : null;
        if (! $bot || ! $r || (int) $r->parent_tenant_id !== (int) $context->tenant->id || $bot->isRemoved()) {
            $context->bot->answerCallbackQuery(text: 'این ربات پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return [null, null];
        }

        return [$r, $bot];
    }
}
