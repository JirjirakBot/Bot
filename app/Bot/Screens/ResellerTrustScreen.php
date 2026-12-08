<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Panel;
use App\Models\Reseller;
use App\Models\ResellerLevel;
use App\Support\Num;
use App\Support\Pager;
use App\Support\ResellerTrust;
use App\Support\Switches;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🎖 امتیاز و سطح خودکار» — the owner's side of the reseller trust score (Support\ResellerTrust),
 * plus «🎖 سطح من» for the reseller and the level gate on a panel.
 *
 *  - the switch and the demotion grace, every weight and every target (each typed on its own prompt);
 *  - each level's «حداقل امتیاز» (typed one at a time, with «بدون شرط»), and a ➕ to the level wizard;
 *  - the ranking of resellers by score, each row opening their card;
 *  - on the reseller card: the score breakdown, «🔄 محاسبه», and «🔒 قفل سطح»;
 *  - on a panel: «🎖 حداقل سطح نماینده» — a picker over the shop's levels and «بدون شرط».
 */
class ResellerTrustScreen extends BotScreen
{
    private const SCOPE = 'users';

    // ── settings ───────────────────────────────────────────────────────────────────────────────

    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $s = ResellerTrust::settings($context->tenant);
        $levels = ResellerTrust::ladder($context->tenant);
        $auto = $levels->whereNotNull('min_score')->count();
        $scored = Reseller::where('parent_tenant_id', $context->tenant->id)->whereNotNull('trust_score')->count();

        $kb = InlineKeyboardMarkup::make()
            ->addRow(Switches::flag($s['auto_level'], 'سطح خودکار', 'rtrusttoggle'))
            ->addRow(InlineKeyboardButton::make('⏳ مهلت تنزل: '.($s['grace_days'] > 0 ? Num::persian((string) $s['grace_days']).' روز' : 'فوری'), callback_data: 'rtrustnum:grace'))
            ->addRow(InlineKeyboardButton::make('🎚 حداقل امتیاز سطح‌ها ('.Num::persian((string) $auto).' از '.Num::persian((string) $levels->count()).')', callback_data: 'rtrustlvls'))
            ->addRow(InlineKeyboardButton::make('⚖️ وزن‌ها و هدف‌های امتیاز', callback_data: 'rtrustw'))
            ->addRow(
                InlineKeyboardButton::make('🏆 رتبهٔ نمایندگان ('.Num::persian((string) $scored).')', callback_data: 'rtrustlist:0'),
                InlineKeyboardButton::make('🔄 محاسبهٔ همه', callback_data: 'rtrustrun'),
            )
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rshub'));

        $context->bot->editMessageText(
            text: Ui::screen('🎖 امتیاز اعتماد و سطح خودکار',
                Ui::field('🤖', 'سطح خودکار', $s['auto_level'] ? 'روشن' : 'خاموش (فقط امتیاز محاسبه و نمایش داده می‌شود)'),
                Ui::field('⏳', 'مهلت تنزل', $s['grace_days'] > 0 ? Num::persian((string) $s['grace_days']).' روز زیر حد سطح' : 'بدون مهلت'),
                '',
                'هر نماینده هر روز یک امتیاز ۰ تا ۱۰۰ از دادهٔ واقعی می‌گیرد: قدمت، تعداد و حجم فروش، نسبت بازپرداخت، شارژ اعتبار و بدهی/تأخیر (فرمول در «⚖️ وزن‌ها»).',
                'اگر سطح خودکار روشن باشد، نماینده به بالاترین سطحی که حداقل امتیازش را دارد ارتقا می‌یابد (فوری)، و فقط بعد از «مهلت تنزل» روزِ پیوسته زیر حد سطح فعلی پایین می‌آید. سطحی که حداقل امتیاز ندارد هیچ‌وقت خودکار برداشته نمی‌شود. نمایندهٔ «🔒 قفل‌شده» هرگز جابه‌جا نمی‌شود. هر جابه‌جایی به نماینده اطلاع داده و در گزارش فعالیت ثبت می‌شود.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function toggle(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $on = ! ResellerTrust::settings($context->tenant)['auto_level'];
        ResellerTrust::save($context->tenant, 'auto_level', $on);
        AuditLog::record($context->tenant->id, 'reseller_trust.auto_level', $context->telegramId(), $context->tenant, ['on' => $on]);
        $context->bot->answerCallbackQuery(text: $on ? 'روشن شد ✅' : 'خاموش شد');
        $this->index($context);
    }

    /** «⚖️ وزن‌ها و هدف‌ها» — every number the score is made of, each its own button. */
    public function weights(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $s = ResellerTrust::settings($context->tenant);
        $total = array_sum($s['weights']);

        $kb = InlineKeyboardMarkup::make();
        $lines = [];
        foreach (ResellerTrust::PARTS as $key => [$label]) {
            $share = $total > 0 ? round($s['weights'][$key] / $total * 100, 1) : 0;
            $kb->addRow(InlineKeyboardButton::make($label.': وزن '.Num::persian((string) $s['weights'][$key]), callback_data: "rtrustnum:w.{$key}"));
            $lines[] = $label.' — '.Num::persian((string) $share).' امتیاز از ۱۰۰';
        }
        foreach (ResellerTrust::TARGETS as $key => [$label, , , $unit]) {
            $kb->addRow(InlineKeyboardButton::make('🎯 '.Ui::label($label, 40).': '.number_format($s['targets'][$key]), callback_data: "rtrustnum:t.{$key}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rtrust'));

        $context->bot->editMessageText(
            text: Ui::screen('⚖️ وزن‌ها و هدف‌های امتیاز', ...[
                'وزن‌ها نسبی‌اند (جمعشان ۱۰۰ نیست هم مشکلی ندارد)؛ سهم هر بخش از ۱۰۰ امتیاز این است:',
                ...$lines,
                '',
                'هر بخش کسری از «هدف» خودش است (سقف ۱ = کامل): فروش معتبر ۳۰ روز ÷ هدف فروش، حجم فروش معتبر ۹۰ روز ÷ هدف حجم، مشتری متفاوت ÷ هدف مشتری، مبلغ شارژ ۹۰ روز ÷ هدف شارژ. «فروش معتبر» یعنی: مبلغ دست‌کم برابر حداقل فروش (۰ = نصف ارزان‌ترین پلن)، بازپرداخت‌نشده، و سرویسی که ترافیک مصرف کرده (یا کمتر از ۷ روز از فروشش گذشته)؛ سهم هر مشتری از تعداد و حجم به سقف درصدی محدود است؛ خریدهای خود نماینده (برای فروش دستی) یک مشتری حساب می‌شوند و در «مشتری متفاوت» نمی‌آیند. بازپرداخت: ۱ − (بازپرداخت ÷ کل خریدهای ۹۰ روز) ÷ بازپرداخت مجاز؛ بدون خرید نیم‌امتیاز. بدهی: بدون بدهی کامل است، وگرنه میانگین «جای باقی‌مانده تا سقف بدهی» و «کم‌بودن روزهای بدهی». نمایندهٔ مسدود امتیاز صفر دارد. وزن ۰ یک بخش را حذف می‌کند.',
            ]),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** `rtrustnum:{field}` — field is «grace», «w.{part}» or «t.{target}». */
    public function askNumber(BotContext $context, string $field): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $spec = $this->spec($field, $context);
        if ($spec === null) {
            $context->bot->answerCallbackQuery(text: 'این دکمه از یک پیام قدیمی است. صفحه را دوباره باز کنید.', show_alert: true);

            return;
        }
        $this->ask($context, $context->user(), "rtrustnum:{$field}",
            "🎖 {$spec['label']}\nالان: ".number_format($spec['current'])."\nمقدار تازه را بفرستید ({$spec['min']} تا ".number_format($spec['max']).'):',
            edit: true);
    }

    /** TextRouter `rtrustnum` => KEYED. */
    public function saveNumber(BotContext $context, BotUser $admin, string $field, string $value): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        $spec = $this->spec($field, $context);
        if ($spec === null) {
            $this->wizard->clear($admin);

            return;
        }
        $number = Num::wholeOrNull($value);
        if ($number === null || $number < $spec['min'] || $number > $spec['max']) {
            $this->reask($context, $admin, "rtrustnum:{$field}", "❌ فقط یک عدد صحیح بین {$spec['min']} و ".number_format($spec['max']).' بفرستید:');

            return;
        }
        match (true) {
            $field === 'grace' => ResellerTrust::save($context->tenant, 'grace_days', $number),
            str_starts_with($field, 'w.') => ResellerTrust::save($context->tenant, 'weights', $number, substr($field, 2)),
            default => ResellerTrust::save($context->tenant, 'targets', $number, substr($field, 2)),
        };
        AuditLog::record($context->tenant->id, 'reseller_trust.updated', (int) $admin->telegram_id, $context->tenant, [$field => $number]);
        $this->wizard->clear($admin);
        $context->bot->sendMessage(text: '✅ ذخیره شد.', reply_markup: $this->backTo($field === 'grace' ? 'rtrust' : 'rtrustw', '🔙 بازگشت'));
    }

    /** @return array{label:string, current:int, min:int, max:int}|null */
    private function spec(string $field, BotContext $context): ?array
    {
        $s = ResellerTrust::settings($context->tenant);
        if ($field === 'grace') {
            return ['label' => 'مهلت تنزل (روز؛ ۰ = فوری)', 'current' => $s['grace_days'], 'min' => 0, 'max' => ResellerTrust::MAX_GRACE_DAYS];
        }
        [$kind, $key] = array_pad(explode('.', $field, 2), 2, '');
        if ($kind === 'w' && isset(ResellerTrust::PARTS[$key])) {
            return ['label' => 'وزن «'.ResellerTrust::PARTS[$key][0].'» (۰ = حذف از امتیاز)', 'current' => $s['weights'][$key], 'min' => 0, 'max' => ResellerTrust::MAX_WEIGHT];
        }
        if ($kind === 't' && isset(ResellerTrust::TARGETS[$key])) {
            return [
                'label' => ResellerTrust::TARGETS[$key][0], 'current' => $s['targets'][$key],
                'min' => in_array($key, ResellerTrust::ZERO_OK, true) ? 0 : 1, 'max' => ResellerTrust::TARGETS[$key][2],
            ];
        }

        return null;
    }

    // ── levels' thresholds ─────────────────────────────────────────────────────────────────────

    public function levels(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $levels = ResellerTrust::ladder($context->tenant)->reverse()->values();

        $kb = InlineKeyboardMarkup::make();
        foreach ($levels as $level) {
            $row = [InlineKeyboardButton::make(
                '🎚 '.Ui::label((string) $level->name, 24).' · '.($level->min_score !== null ? 'از '.Num::persian((string) $level->min_score) : 'بدون حداقل'),
                callback_data: "rtrustmin:{$level->id}",
            )];
            if ($level->min_score !== null) {
                $row[] = InlineKeyboardButton::make('🗑', callback_data: "rtrustminclear:{$level->id}");
            }
            $kb->addRow(...$row);
        }
        $kb->addRow(InlineKeyboardButton::make('➕ افزودن سطح', callback_data: 'rlvlnew', style: Ui::PRIMARY));
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rtrust'));

        $context->bot->editMessageText(
            text: Ui::screen('🎚 حداقل امتیاز سطح‌ها',
                $levels->isEmpty() ? 'هنوز سطحی نساخته‌اید.' : 'بالاترین سطح بالاست. سطحِ «بدون حداقل» خودکار داده نمی‌شود و خودکار هم برداشته نمی‌شود؛ فقط خودتان می‌دهید.',
                '🗑 حداقل را برمی‌دارد (سطح از نردبان خودکار بیرون می‌رود).',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function askMin(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, self::SCOPE) || ! ($level = $this->level($context, $id))) {
            return;
        }
        $this->ask($context, $context->user(), "rtrustmin:{$level->id}",
            '🎚 حداقل امتیاز برای سطح «'.$level->name."»\nالان: ".($level->min_score !== null ? Num::persian((string) $level->min_score) : 'بدون حداقل')
            ."\nعددی بین ۰ تا ۱۰۰ بفرستید، یا «بدون شرط»:",
            edit: true,
            extraRows: [[InlineKeyboardButton::make('➖ بدون شرط', callback_data: "rtrustminclear:{$level->id}")]]);
    }

    /** TextRouter `rtrustmin` => KEYED_INT. */
    public function saveMin(BotContext $context, BotUser $admin, int $id, string $value): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        $level = ResellerLevel::where('tenant_id', $context->tenant->id)->find($id);
        if (! $level) {
            $this->wizard->clear($admin);
            $context->bot->sendMessage(text: 'این سطح پیدا نشد؛ ممکن است حذف شده باشد.', reply_markup: $this->backTo('rtrustlvls'));

            return;
        }
        $number = Num::wholeOrNull($value);
        if ($number === null || $number < 0 || $number > 100) {
            $this->reask($context, $admin, "rtrustmin:{$id}", '❌ فقط یک عدد صحیح بین ۰ و ۱۰۰ بفرستید:');

            return;
        }
        $this->setMin($context, $level, $number, (int) $admin->telegram_id);
        $this->wizard->clear($admin);
        $context->bot->sendMessage(text: '✅ حداقل امتیاز سطح «'.$level->name.'» '.Num::persian((string) $number).' شد.', reply_markup: $this->backTo('rtrustlvls', '🔙 بازگشت'));
    }

    public function clearMin(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, self::SCOPE) || ! ($level = $this->level($context, $id))) {
            return;
        }
        $this->wizard->clear($context->user());
        $this->setMin($context, $level, null, $context->telegramId());
        $context->bot->answerCallbackQuery(text: 'حداقل برداشته شد ✅');
        $this->levels($context);
    }

    private function setMin(BotContext $context, ResellerLevel $level, ?int $min, int $actor): void
    {
        $was = $level->min_score;
        $level->update(['min_score' => $min]);
        AuditLog::record($context->tenant->id, 'reseller_level.min_score', $actor, $level, ['from' => $was, 'to' => $min]);
    }

    private function level(BotContext $context, int $id): ?ResellerLevel
    {
        $level = ResellerLevel::where('tenant_id', $context->tenant->id)->find($id);
        if (! $level) {
            $context->bot->answerCallbackQuery(text: 'این سطح پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }

        return $level;
    }

    // ── ranking and recompute ──────────────────────────────────────────────────────────────────

    public function ranking(BotContext $context, int $page = 0): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $query = Reseller::where('parent_tenant_id', $context->tenant->id)->where('status', 'active');
        $total = (clone $query)->count();
        $page = Pager::clamp($page, $total);
        $rows = $query->with(['botUser', 'priceLevel'])->orderByRaw('trust_score is null')->orderByDesc('trust_score')->orderBy('id')
            ->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        $kb = InlineKeyboardMarkup::make();
        foreach ($rows as $r) {
            $kb->addRow(InlineKeyboardButton::make(
                ($r->trust_score !== null ? Num::persian((string) $r->trust_score) : '—').' · '
                .Ui::label((string) ($r->botUser?->first_name ?: 'نماینده #'.$r->id), 20)
                .($r->priceLevel ? ' · '.Ui::label((string) $r->priceLevel->name, 12) : '').($r->level_locked ? ' 🔒' : ''),
                callback_data: "adminres:{$r->id}",
            ));
        }
        Pager::addNav($kb, $total, $page, fn (int $pg) => "rtrustlist:{$pg}");
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rtrust'));

        $context->bot->editMessageText(
            text: Ui::screen('🏆 رتبهٔ نمایندگان',
                $total === 0 ? 'نمایندهٔ فعالی نیست.' : '📄 '.Pager::label($total, $page),
                'امتیاز · نام · سطح (🔒 = قفل). روی هر نماینده بزنید تا کارتش باز شود.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** «🔄 محاسبهٔ همه» — scores only; levels move in the daily run. */
    public function runAll(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $n = 0;
        Reseller::where('parent_tenant_id', $context->tenant->id)->where('status', 'active')->with('botUser')->orderBy('id')
            ->each(function (Reseller $r) use ($context, &$n): void {
                ResellerTrust::refresh($r, $context->tenant);
                $n++;
            });
        $context->bot->answerCallbackQuery(text: 'امتیاز '.Num::persian((string) $n).' نماینده محاسبه شد ✅');
        $this->ranking($context, 0);
    }

    // ── one reseller's card ────────────────────────────────────────────────────────────────────

    /** «🎖 امتیاز و سطح» on the owner's card: the same text the reseller sees, plus the owner's lines. */
    public function card(BotContext $context, int $resellerId, bool $recompute = false): void
    {
        if (! $this->requireAdmin($context, self::SCOPE)) {
            return;
        }
        $r = Reseller::where('parent_tenant_id', $context->tenant->id)->with(['botUser', 'priceLevel'])->find($resellerId);
        if (! $r) {
            $context->bot->answerCallbackQuery(text: 'این نماینده پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        if ($recompute) {
            ResellerTrust::refresh($r, $context->tenant);
            $r = $r->fresh(['botUser', 'priceLevel']) ?? $r;
        }

        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('🔄 محاسبهٔ دوباره', callback_data: "aresscorerun:{$r->id}"),
                InlineKeyboardButton::make(($r->level_locked ? '🔓 باز کردن قفل سطح' : '🔒 قفل سطح'), callback_data: "areslock:{$r->id}"),
            )
            ->addRow(InlineKeyboardButton::make('💲 تغییر سطح', callback_data: "areslvl:{$r->id}"))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "adminres:{$r->id}"));

        $context->bot->editMessageText(text: Ui::clip(ResellerTrust::levelText($r, forOwner: true), 4000), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function recompute(BotContext $context, int $resellerId): void
    {
        $this->card($context, $resellerId, recompute: true);
    }

    public function toggleLock(BotContext $context, int $resellerId): void
    {
        if (! $this->requireAdmin($context, self::SCOPE)) {
            return;
        }
        $r = Reseller::where('parent_tenant_id', $context->tenant->id)->find($resellerId);
        if (! $r) {
            $context->bot->answerCallbackQuery(text: 'این نماینده پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $locked = ! $r->level_locked;
        $r->forceFill(['level_locked' => $locked, 'level_below_since' => null])->save();
        AuditLog::record($context->tenant->id, 'reseller.level_lock', $context->telegramId(), $r, ['locked' => $locked]);
        $context->bot->answerCallbackQuery(text: $locked ? 'سطح قفل شد 🔒' : 'قفل سطح برداشته شد');
        $this->card($context, $resellerId);
    }

    // ── «🎖 سطح من» (the reseller) ─────────────────────────────────────────────────────────────

    public function mine(BotContext $context): void
    {
        $reseller = ($context->tenant->type === 'reseller' ? Reseller::owning($context->tenant) : null) ?? $context->user()->reseller;
        if (! $reseller || $reseller->trashed()) {
            $context->bot->answerCallbackQuery(text: 'نمایندگی برای شما ثبت نشده است.', show_alert: true);

            return;
        }
        // Their own sub-bot is a different tenant from the shop whose levels these are; the row names it.
        if ($reseller->trust_score === null) {
            ResellerTrust::refresh($reseller);
        }

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'reseller:limits'));
        $context->bot->editMessageText(text: Ui::clip(ResellerTrust::levelText($reseller), 4000), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    // ── a panel's minimum level ────────────────────────────────────────────────────────────────

    public function panelPicker(BotContext $context, int $panelId): void
    {
        if (! $this->requireOwner($context, 'catalog') || ! ($panel = $this->panel($context, $panelId))) {
            return;
        }
        $levels = ResellerTrust::ladder($context->tenant)->reverse()->values();
        $current = (int) ($panel->meta[ResellerTrust::PANEL_KEY] ?? 0);

        $kb = InlineKeyboardMarkup::make();
        foreach ($levels as $level) {
            $kb->addRow(InlineKeyboardButton::make(
                ($current === (int) $level->id ? '✅ ' : '').Ui::label((string) $level->name, 30),
                callback_data: "pmlvlset:{$panel->id}:{$level->id}",
            ));
        }
        $kb->addRow(InlineKeyboardButton::make(($current === 0 ? '✅ ' : '').'➖ بدون شرط (همه)', callback_data: "pmlvlset:{$panel->id}:0"));
        $kb->addRow(InlineKeyboardButton::make('➕ افزودن سطح', callback_data: 'rlvlnew', style: Ui::PRIMARY));
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "panelsale:{$panel->id}"));

        $context->bot->editMessageText(
            text: Ui::screen('🎖 حداقل سطح نماینده برای «'.e((string) $panel->name).'»',
                'نمایندهٔ زیر این سطح این سرور را برای فروش نمی‌بیند (سرویس‌های موجودش کار می‌کند). ترتیب سطح‌ها همان نردبان «حداقل امتیاز» است؛ مشتری عادی و نمایندهٔ همان سطح یا بالاتر اثری نمی‌گیرند.',
                $levels->isEmpty() ? 'هنوز سطحی نساخته‌اید.' : '',
            ),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function setPanelLevel(BotContext $context, int $panelId, int $levelId): void
    {
        if (! $this->requireOwner($context, 'catalog') || ! ($panel = $this->panel($context, $panelId))) {
            return;
        }
        $level = $levelId > 0 ? ResellerLevel::where('tenant_id', $context->tenant->id)->find($levelId) : null;
        if ($levelId > 0 && ! $level) {
            $context->bot->answerCallbackQuery(text: 'این سطح پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $meta = (array) $panel->meta;
        $was = $meta[ResellerTrust::PANEL_KEY] ?? null;
        if ($level) {
            $meta[ResellerTrust::PANEL_KEY] = (int) $level->id;
        } else {
            unset($meta[ResellerTrust::PANEL_KEY]);
        }
        $panel->update(['meta' => $meta]);
        AuditLog::record($context->tenant->id, 'panel.min_level', $context->telegramId(), $panel, ['from' => $was, 'to' => $level?->id]);
        $context->bot->answerCallbackQuery(text: $level ? 'ثبت شد ✅' : 'شرط برداشته شد ✅');
        $this->panelPicker($context, $panelId);
    }

    private function panel(BotContext $context, int $id): ?Panel
    {
        $panel = Panel::where('tenant_id', $context->tenant->id)->find($id);
        if (! $panel) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }

        return $panel;
    }
}
