<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Panel;
use App\Models\PanelTransferRule;
use App\Support\Pager;
use App\Support\TransferRules;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🔀 قوانین انتقال» on a panel's screen — the routes leaving this server.
 *
 * Each row is one directed route (this server → another): allowed or not, and an optional
 * coefficient on the remaining volume and on the remaining time. One-way is two routes, one from each
 * server's own screen. What a route means, and how it outranks the panel flags and meets the shop's
 * location-change mode, is App\Support\TransferRules.
 *
 * The create wizard: target server (tap) → allowed? (tap) → volume coefficient (typed, or «بدون
 * ضریب») → time coefficient (typed, or «بدون ضریب»). A denied route has nothing to scale, so it is
 * saved at the second step. Every callback is `ptr…`, named apart so no `{param}` pattern swallows
 * another.
 */
class PanelTransferScreen extends BotScreen
{
    private const SCOPE = 'panels';

    private const WIZARD = 'transfer_wizard';

    // ── the list ────────────────────────────────────────────────────────

    public function index(BotContext $context, int $panelId, int $page = 0): void
    {
        $panel = $this->panel($context, $panelId);
        if (! $panel) {
            return;
        }

        $out = PanelTransferRule::where('tenant_id', $context->tenant->id)
            ->where('from_panel_id', $panel->id)->with('toPanel')->orderBy('id')->get();
        $in = PanelTransferRule::where('tenant_id', $context->tenant->id)
            ->where('to_panel_id', $panel->id)->with('fromPanel')->orderBy('id')->get();

        // Paged: three buttons a rule, so a shop past thirty-odd servers drew more than the 100
        // buttons Telegram accepts and the list never appeared at all.
        $total = $out->count();
        $page = Pager::clamp($page, $total);
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('➕ افزودن قانون', callback_data: "ptrnew:{$panel->id}", style: Ui::CONFIRM));
        foreach ($out->slice(Pager::offset($page), Pager::PER_PAGE) as $rule) {
            $kb->addRow(
                InlineKeyboardButton::make(self::rowLabel($rule), callback_data: "ptrview:{$rule->id}"),
                InlineKeyboardButton::make('✏️', callback_data: "ptrview:{$rule->id}"),
                InlineKeyboardButton::make('🗑', callback_data: "ptrdelask:{$rule->id}"),
            );
        }
        Pager::addNav($kb, $total, $page, fn (int $p) => "ptrlistp:{$panel->id}:{$p}");
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "apanel:{$panel->id}"));

        $incoming = $in->isEmpty() ? [] : array_merge(['', '↩️ قوانین ورود به این سرور (از صفحهٔ همان سرورها ویرایش می‌شوند):'],
            $in->map(fn (PanelTransferRule $r) => ($r->allowed ? '✅ ' : '⛔ ').'از «'.Ui::label((string) ($r->fromPanel?->name ?? '—'), 24).'»')->all());

        $context->bot->editMessageText(
            text: Ui::screen('🔀 قوانین انتقال «'.Ui::label((string) $panel->name, 30).'»',
                'سرویس‌های روی این سرور به کدام سرورها منتقل شوند، و حجم و زمان باقی‌مانده با چه ضریبی.',
                'سروری که قانون ندارد از کلیدهای «انتقال به این سرور» و «خروج از این سرور» پیروی می‌کند.',
                'برای انتقال یک‌طرفه، مسیر برگشت را از صفحهٔ سرور مقصد «⛔ ممنوع» کنید.',
                '',
                $out->isEmpty() ? 'هنوز قانونی برای خروج از این سرور ننوشته‌اید.' : '👇 قوانین خروج از این سرور:'
                    .($total > Pager::PER_PAGE ? ' ('.Pager::label($total, $page).')' : ''),
                ...$incoming,
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    // ── creating ────────────────────────────────────────────────────────

    /** Step 1 of 4: which server. Servers that already have a route from here are left out. */
    public function create(BotContext $context, int $panelId): void
    {
        $panel = $this->panel($context, $panelId);
        if (! $panel) {
            return;
        }

        $taken = PanelTransferRule::where('tenant_id', $context->tenant->id)
            ->where('from_panel_id', $panel->id)->pluck('to_panel_id')->map(fn ($id) => (int) $id)->all();
        $targets = $context->tenant->panels()->whereKeyNot($panel->id)->whereNotIn('id', $taken)->orderBy('name')->get();

        if ($targets->isEmpty()) {
            $context->bot->answerCallbackQuery(text: 'برای همهٔ سرورهای دیگر قانون نوشته‌اید (یا سرور دیگری ندارید). از فهرست ویرایش کنید.', show_alert: true);

            return;
        }

        $kb = InlineKeyboardMarkup::make();
        foreach ($targets as $target) {
            $kb->addRow(InlineKeyboardButton::make('🖥 '.Ui::label((string) $target->name, 40), callback_data: "ptrpick:{$panel->id}:{$target->id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('❌ لغو', callback_data: "ptrlist:{$panel->id}"));

        $context->bot->editMessageText(
            text: Ui::screen('🔀 قانون تازه (۱ از ۴)', 'از «'.Ui::label((string) $panel->name, 30).'» به کدام سرور؟'),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Step 2 of 4: allowed or not. */
    public function pickTarget(BotContext $context, int $panelId, int $toId): void
    {
        [$panel, $to] = $this->pair($context, $panelId, $toId);
        if (! $panel) {
            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen('🔀 قانون تازه (۲ از ۴)',
                'انتقال از «'.Ui::label((string) $panel->name, 30).'» به «'.Ui::label((string) $to->name, 30).'»:',
                '✅ مجاز — سرور مقصد در «تغییر لوکیشن» نمایش داده می‌شود (حتی اگر «انتقال به این سرور» آن خاموش باشد).',
                '⛔ ممنوع — این سرور هیچ‌وقت برای سرویس‌های این سرور نمایش داده نمی‌شود.',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(
                    InlineKeyboardButton::make('✅ مجاز', callback_data: "ptrallow:{$panel->id}:{$to->id}:1", style: Ui::CONFIRM),
                    InlineKeyboardButton::make('⛔ ممنوع', callback_data: "ptrallow:{$panel->id}:{$to->id}:0", style: Ui::DESTRUCTIVE),
                )
                ->addRow(InlineKeyboardButton::make('❌ لغو', callback_data: "ptrlist:{$panel->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    /** The answer to step 2. A denied route is saved here; an allowed one goes on to its coefficients. */
    public function pickAllowed(BotContext $context, int $panelId, int $toId, bool $allowed): void
    {
        [$panel, $to] = $this->pair($context, $panelId, $toId);
        if (! $panel) {
            return;
        }

        $admin = $context->user();
        if (! $allowed) {
            $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
            $this->store($context, $panel, $to, false, null, null);
            $context->bot->answerCallbackQuery(text: '⛔ ثبت شد: انتقال به «'.Ui::label((string) $to->name, 30).'» ممنوع است.');
            $this->index($context, $panel->id);

            return;
        }

        $admin->update(['meta' => array_merge($this->wizard->withoutTransient($admin->meta ?? []), [
            'awaiting' => "ptrvol:{$panel->id}",
            self::WIZARD => ['from' => $panel->id, 'to' => $to->id],
        ])]);

        $context->bot->editMessageText(
            text: Ui::screen('🔀 قانون تازه (۳ از ۴)', ...self::ratioPrompt('حجم', '۰٫۸ یعنی ۱۰ گیگ باقی‌مانده می‌شود ۸ گیگ؛ ۱٫۵ یعنی می‌شود ۱۵ گیگ.')),
            reply_markup: self::skipKeyboard('ptrvskip'),
        );
        $context->bot->answerCallbackQuery();
    }

    /** Step 3 of 4, typed. `ptrvol:{from}` — the origin rides in the state so ❌ لغو knows where to go. */
    public function saveVolume(BotContext $context, BotUser $admin, int $panelId, string $text): void
    {
        if (! $this->typedAdmin($context, $admin)) {
            return;
        }
        $ratio = TransferRules::parseRatio($text);
        if ($ratio === null) {
            // The fallback disarms the step before routing here, so a rejected answer re-arms it.
            $this->wizard->arm($admin, "ptrvol:{$panelId}");
            $context->bot->sendMessage(text: self::badRatio(), reply_markup: self::skipKeyboard('ptrvskip'));

            return;
        }

        $this->afterVolume($context, $admin, $panelId, $ratio, edit: false);
    }

    /** «بدون ضریب» on step 3. */
    public function skipVolume(BotContext $context): void
    {
        if (! $this->requireAdmin($context, self::SCOPE)) {
            return;
        }
        $admin = $context->user();
        $this->afterVolume($context, $admin, (int) (($admin->meta[self::WIZARD] ?? [])['from'] ?? 0), null, edit: true);
    }

    private function afterVolume(BotContext $context, BotUser $admin, int $panelId, ?float $ratio, bool $edit): void
    {
        $wizard = (array) ($admin->meta[self::WIZARD] ?? []);
        if ((int) ($wizard['from'] ?? 0) !== $panelId || $panelId <= 0 || ! isset($wizard['to'])) {
            $this->stale($context, $edit);

            return;
        }

        $wizard['volume'] = $ratio;
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => "ptrtime:{$panelId}", self::WIZARD => $wizard])]);

        $text = Ui::screen('🔀 قانون تازه (۴ از ۴)',
            '✅ ضریب حجم: '.TransferRules::label($ratio),
            '',
            ...self::ratioPrompt('زمان', '۰٫۷۵ یعنی ۲۰ روز باقی‌مانده می‌شود ۱۵ روز؛ ۲ یعنی می‌شود ۴۰ روز.'),
        );
        if ($edit) {
            $context->bot->editMessageText(text: $text, reply_markup: self::skipKeyboard('ptrtskip'));
            $context->bot->answerCallbackQuery();

            return;
        }
        $context->bot->sendMessage(text: $text, reply_markup: self::skipKeyboard('ptrtskip'));
    }

    /** Step 4 of 4, typed — and the route is saved. */
    public function saveTime(BotContext $context, BotUser $admin, int $panelId, string $text): void
    {
        if (! $this->typedAdmin($context, $admin)) {
            return;
        }
        $ratio = TransferRules::parseRatio($text);
        if ($ratio === null) {
            $this->wizard->arm($admin, "ptrtime:{$panelId}");
            $context->bot->sendMessage(text: self::badRatio(), reply_markup: self::skipKeyboard('ptrtskip'));

            return;
        }

        $this->finish($context, $admin, $panelId, $ratio, edit: false);
    }

    /** «بدون ضریب» on step 4. */
    public function skipTime(BotContext $context): void
    {
        if (! $this->requireAdmin($context, self::SCOPE)) {
            return;
        }
        $admin = $context->user();
        $this->finish($context, $admin, (int) (($admin->meta[self::WIZARD] ?? [])['from'] ?? 0), null, edit: true);
    }

    private function finish(BotContext $context, BotUser $admin, int $panelId, ?float $timeRatio, bool $edit): void
    {
        $wizard = (array) ($admin->meta[self::WIZARD] ?? []);
        $panel = $panelId > 0 ? $context->tenant->panels()->find($panelId) : null;
        $to = isset($wizard['to']) ? $context->tenant->panels()->find((int) $wizard['to']) : null;
        if ((int) ($wizard['from'] ?? 0) !== $panelId || ! $panel || ! $to || (int) $to->id === (int) $panel->id
            || ! array_key_exists('volume', $wizard)) {
            $this->stale($context, $edit);

            return;
        }

        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
        $rule = $this->store($context, $panel, $to, true, TransferRules::clamp($wizard['volume'] === null ? null : (float) $wizard['volume']), $timeRatio);

        $text = "✅ قانون انتقال ثبت شد.\n".self::rowLabel($rule->load('toPanel'));
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🔀 قوانین انتقال', callback_data: "ptrlist:{$panel->id}"));
        if ($edit) {
            $context->bot->editMessageText(text: $text, reply_markup: $kb);
            $context->bot->answerCallbackQuery();

            return;
        }
        $context->bot->sendMessage(text: $text, reply_markup: $kb);
    }

    private function store(BotContext $context, Panel $from, Panel $to, bool $allowed, ?float $volume, ?float $time): PanelTransferRule
    {
        $rule = PanelTransferRule::updateOrCreate(
            ['from_panel_id' => $from->id, 'to_panel_id' => $to->id],
            ['tenant_id' => $context->tenant->id, 'allowed' => $allowed, 'volume_ratio' => $volume, 'time_ratio' => $time],
        );
        AuditLog::record($context->tenant->id, 'panel.transfer_rule.saved', $context->telegramId(), $rule, [
            'from' => $from->id, 'to' => $to->id, 'allowed' => $allowed, 'volume_ratio' => $volume, 'time_ratio' => $time,
        ]);

        return $rule;
    }

    // ── one route ───────────────────────────────────────────────────────

    public function detail(BotContext $context, int $ruleId): void
    {
        $rule = $this->rule($context, $ruleId);
        if (! $rule) {
            return;
        }

        $from = (string) ($rule->fromPanel?->name ?? '—');
        $to = (string) ($rule->toPanel?->name ?? '—');
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(
                $rule->allowed ? '✅ مجاز — بزنید تا ممنوع شود' : '⛔ ممنوع — بزنید تا مجاز شود',
                callback_data: "ptrtog:{$rule->id}",
                style: $rule->allowed ? Ui::CONFIRM : Ui::DESTRUCTIVE,
            ));
        if ($rule->allowed) {
            $kb->addRow(
                InlineKeyboardButton::make('✏️ ضریب حجم: '.TransferRules::label($rule->volume_ratio), callback_data: "ptredv:{$rule->id}"),
                InlineKeyboardButton::make('✏️ ضریب زمان: '.TransferRules::label($rule->time_ratio), callback_data: "ptredt:{$rule->id}"),
            );
        }
        $kb->addRow(InlineKeyboardButton::make('🗑 حذف قانون', callback_data: "ptrdelask:{$rule->id}", style: Ui::DESTRUCTIVE))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "ptrlist:{$rule->from_panel_id}"));

        $context->bot->editMessageText(
            text: Ui::screen('🔀 «'.Ui::label($from, 30).'» ← «'.Ui::label($to, 30).'»',
                'وضعیت: '.($rule->allowed ? '✅ مجاز' : '⛔ ممنوع'),
                ...($rule->allowed ? [
                    '📊 ضریب حجم باقی‌مانده: '.TransferRules::label($rule->volume_ratio),
                    '📅 ضریب زمان باقی‌مانده: '.TransferRules::label($rule->time_ratio),
                    '',
                    $rule->prices()
                        ? 'این مسیر با ضریب خودش قیمت‌گذاری می‌شود: اختلاف قیمت گرفته نمی‌شود و کاهش خودکار حجم اعمال نمی‌شود (هزینهٔ ثابت تغییر لوکیشن همچنان گرفته می‌شود).'
                        : 'بدون ضریب، قانون «تغییر لوکیشن به لوکیشن گران‌تر» فروشگاه روی این مسیر اعمال می‌شود.',
                ] : []),
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function toggle(BotContext $context, int $ruleId): void
    {
        $rule = $this->rule($context, $ruleId);
        if (! $rule) {
            return;
        }

        $rule->update(['allowed' => ! $rule->allowed]);
        AuditLog::record($context->tenant->id, 'panel.transfer_rule.toggled', $context->telegramId(), $rule, ['allowed' => $rule->allowed]);
        $this->detail($context, $rule->id);
    }

    /** ✏️ one coefficient: `$axis` is 'v' (volume) or 't' (time). */
    public function askRatio(BotContext $context, int $ruleId, string $axis): void
    {
        $rule = $this->rule($context, $ruleId);
        if (! $rule) {
            return;
        }

        $volume = $axis === 'v';
        $admin = $context->user();
        $admin->update(['meta' => array_merge($this->wizard->withoutTransient($admin->meta ?? []), [
            'awaiting' => ($volume ? 'ptrvoled:' : 'ptrtimeed:').$rule->id,
        ])]);

        $current = $volume ? $rule->volume_ratio : $rule->time_ratio;
        $context->bot->editMessageText(
            text: Ui::screen('✏️ ضریب '.($volume ? 'حجم' : 'زمان'),
                'الان: '.TransferRules::label($current),
                '',
                ...self::ratioPrompt($volume ? 'حجم' : 'زمان', ''),
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('⏭ بدون ضریب', callback_data: ($volume ? 'ptrclrv:' : 'ptrclrt:').$rule->id))
                ->addRow(InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel')),
        );
        $context->bot->answerCallbackQuery();
    }

    public function saveVolumeEdit(BotContext $context, BotUser $admin, int $ruleId, string $text): void
    {
        $this->saveRatioEdit($context, $admin, $ruleId, $text, 'volume_ratio');
    }

    public function saveTimeEdit(BotContext $context, BotUser $admin, int $ruleId, string $text): void
    {
        $this->saveRatioEdit($context, $admin, $ruleId, $text, 'time_ratio');
    }

    private function saveRatioEdit(BotContext $context, BotUser $admin, int $ruleId, string $text, string $column): void
    {
        if (! $this->typedAdmin($context, $admin)) {
            return;
        }
        $rule = PanelTransferRule::where('tenant_id', $context->tenant->id)->find($ruleId);
        if (! $rule) {
            $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
            $context->bot->sendMessage(text: 'این قانون پیدا نشد؛ ممکن است حذف شده باشد.', reply_markup: $this->backTo('admin:panels'));

            return;
        }

        $ratio = TransferRules::parseRatio($text);
        if ($ratio === null) {
            $this->reask($context, $admin, ($column === 'volume_ratio' ? 'ptrvoled:' : 'ptrtimeed:').$rule->id, self::badRatio());

            return;
        }

        $rule->update([$column => $ratio]);
        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
        AuditLog::record($context->tenant->id, 'panel.transfer_rule.ratio', (int) $admin->telegram_id, $rule, [$column => $ratio]);
        $context->bot->sendMessage(
            text: '✅ ضریب '.($column === 'volume_ratio' ? 'حجم' : 'زمان').' شد '.TransferRules::label($ratio).'.',
            reply_markup: $this->backTo("ptrview:{$rule->id}", '🔀 مشاهدهٔ قانون'),
        );
    }

    /** «⏭ بدون ضریب» on an edit: the axis goes back to «no coefficient». */
    public function clearRatio(BotContext $context, int $ruleId, string $axis): void
    {
        $rule = $this->rule($context, $ruleId);
        if (! $rule) {
            return;
        }

        $column = $axis === 'v' ? 'volume_ratio' : 'time_ratio';
        $rule->update([$column => null]);
        $admin = $context->user();
        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
        AuditLog::record($context->tenant->id, 'panel.transfer_rule.ratio', $context->telegramId(), $rule, [$column => null]);
        $this->detail($context, $rule->id);
    }

    // ── delete ──────────────────────────────────────────────────────────

    public function confirmDelete(BotContext $context, int $ruleId): void
    {
        $rule = $this->rule($context, $ruleId);
        if (! $rule) {
            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen('🗑 حذف قانون انتقال', self::rowLabel($rule),
                'بعد از حذف، این مسیر دوباره از کلیدهای «انتقال به این سرور» و «خروج از این سرور» پیروی می‌کند.'),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "ptrdel:{$rule->id}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "ptrlist:{$rule->from_panel_id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, int $ruleId): void
    {
        $rule = $this->rule($context, $ruleId);
        if (! $rule) {
            return;
        }

        $from = (int) $rule->from_panel_id;
        AuditLog::record($context->tenant->id, 'panel.transfer_rule.deleted', $context->telegramId(), $rule, ['to' => $rule->to_panel_id]);
        $rule->delete();
        $context->bot->answerCallbackQuery(text: '🗑 قانون حذف شد.');
        $this->index($context, $from);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** «✅ ← آلمان · حجم ×۰٫۸ · زمان ×۰٫۷۵», the one line a route is known by. */
    public static function rowLabel(PanelTransferRule $rule): string
    {
        $to = Ui::label((string) ($rule->toPanel?->name ?? '—'), 22);
        if (! $rule->allowed) {
            return "⛔ ← {$to}";
        }

        $parts = [];
        if ($rule->volume_ratio !== null) {
            $parts[] = 'حجم '.TransferRules::label($rule->volume_ratio);
        }
        if ($rule->time_ratio !== null) {
            $parts[] = 'زمان '.TransferRules::label($rule->time_ratio);
        }

        return "✅ ← {$to}".($parts ? ' · '.implode(' · ', $parts) : '');
    }

    /** @return list<string> */
    private static function ratioPrompt(string $axis, string $example): array
    {
        return array_values(array_filter([
            "ضریب {$axis} باقی‌مانده را بفرستید (بین ۰٫۱ تا ۱۰):",
            $example,
            'کمتر از ۱ کم می‌کند، بیشتر از ۱ زیاد می‌کند. اگر ضریبی نمی‌خواهید «⏭ بدون ضریب» را بزنید.',
        ], fn (string $l) => $l !== ''));
    }

    private static function badRatio(): string
    {
        return '❌ یک عدد بین ۰٫۱ تا ۱۰ بفرستید (مثلاً 0.8 یا ۱٫۵)، یا «⏭ بدون ضریب» را بزنید:';
    }

    private static function skipKeyboard(string $skip): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('⏭ بدون ضریب', callback_data: $skip))
            ->addRow(InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel'));
    }

    private function stale(BotContext $context, bool $edit): void
    {
        $user = $context->user();
        $user->update(['meta' => $this->wizard->withoutTransient($user->meta ?? [])]);
        if ($edit) {
            $context->bot->answerCallbackQuery(text: 'این مرحله دیگر معتبر نیست؛ از اول شروع کنید.', show_alert: true);

            return;
        }
        $context->bot->sendMessage(text: 'این مرحله دیگر معتبر نیست؛ از اول شروع کنید.', reply_markup: $this->backTo('admin:panels', '🖥 پنل‌ها'));
    }

    private function typedAdmin(BotContext $context, BotUser $admin): bool
    {
        return $this->guards->hasScope($context->tenant, (int) $admin->telegram_id, self::SCOPE);
    }

    private function panel(BotContext $context, int $panelId): ?Panel
    {
        if (! $this->requireAdmin($context, self::SCOPE)) {
            return null;
        }

        $panel = $context->tenant->panels()->find($panelId);
        if (! $panel) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }

        return $panel;
    }

    /** @return array{0:?Panel,1:?Panel} */
    private function pair(BotContext $context, int $panelId, int $toId): array
    {
        $panel = $this->panel($context, $panelId);
        if (! $panel) {
            return [null, null];
        }

        $to = $toId !== $panel->id ? $context->tenant->panels()->find($toId) : null;
        if (! $to) {
            $context->bot->answerCallbackQuery(text: 'سرور مقصد پیدا نشد.', show_alert: true);

            return [null, null];
        }

        // Step 1 leaves out servers that already have a route from here, but an older «۱ از ۴» or
        // «۲ از ۴» message (or a second admin) can still name one — and saving it would quietly
        // overwrite that route, coefficients and all. The existing route is edited from the list.
        if (PanelTransferRule::where('tenant_id', $context->tenant->id)
            ->where('from_panel_id', $panel->id)->where('to_panel_id', $to->id)->exists()) {
            $context->bot->answerCallbackQuery(text: 'این مسیر از قبل قانون دارد؛ از فهرست ویرایشش کنید.', show_alert: true);
            $this->index($context, $panel->id);

            return [null, null];
        }

        return [$panel, $to];
    }

    private function rule(BotContext $context, int $ruleId): ?PanelTransferRule
    {
        if (! $this->requireAdmin($context, self::SCOPE)) {
            return null;
        }

        $rule = PanelTransferRule::where('tenant_id', $context->tenant->id)->with(['fromPanel', 'toPanel'])->find($ruleId);
        if (! $rule) {
            $context->bot->answerCallbackQuery(text: 'این قانون پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }

        return $rule;
    }
}
