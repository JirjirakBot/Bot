<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\CustomerSegment;
use App\Models\Plan;
use App\Support\AdminNav;
use App\Support\CustomerSegments;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\OfferCode;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «👥 مخاطب‌ها» — saved, rule-based audiences: list, create (name, then one condition at a time:
 * field → operator → value), view with live preview and sample, rename, add/remove a condition,
 * match all/any, duplicate, archive/restore. Behind the marketing scope. The rules engine and its
 * definitions are Support\CustomerSegments; nothing here changes a price or a group.
 */
class AudiencesScreen extends BotScreen
{
    private const WIZARD = 'aud_wizard';

    public function index(BotContext $context, bool $archived = false): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $rows = CustomerSegment::where('tenant_id', $context->tenant->id)
            ->where('status', $archived ? CustomerSegment::ARCHIVED : CustomerSegment::ACTIVE)
            ->orderByDesc('id')->limit(30)->get();

        $kb = InlineKeyboardMarkup::make();
        foreach ($rows as $s) {
            $kb->addRow(InlineKeyboardButton::make('👥 '.Ui::label($s->name, 28).($s->last_count !== null ? ' · '.Num::persian((string) $s->last_count) : ''), callback_data: 'audv:'.$s->id));
        }
        if (! $archived) {
            $kb->addRow(InlineKeyboardButton::make('➕ مخاطب تازه', callback_data: 'audnew', style: Ui::PRIMARY));
            $kb->addRow(InlineKeyboardButton::make('🗄 بایگانی‌شده‌ها', callback_data: 'audarch'));
        } else {
            $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'audlist'));
        }
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:growth'));

        $this->show($context, Ui::screen($archived ? '🗄 مخاطب‌های بایگانی‌شده' : '👥 مخاطب‌ها',
            $rows->isEmpty()
                ? ($archived ? 'چیزی بایگانی نشده.' : 'هنوز مخاطبی نساخته‌اید. با «➕ مخاطب تازه» گروهی از مشتری‌ها را با شرط‌هایی مثل «سرویس فعال ندارد» یا «بیش از ۳ خرید دارد» بسازید.')
                : 'مخاطب، گروهی از مشتری‌هاست که با شرط تعریف می‌شود و هر بار که استفاده شود دوباره حساب می‌شود.',
            '',
            'ℹ️ مخاطب روی قیمت اثری ندارد؛ برای تخفیف دائمی از «🏷 گروه‌های مشتری» استفاده کنید.',
        ), $kb);
    }

    public function view(BotContext $context, int $id, bool $refresh = false): void
    {
        if (! $this->requireAdmin($context, 'marketing') || ! ($s = $this->segment($context, $id))) {
            return;
        }
        $rules = (array) $s->rules;
        $lines = [];
        foreach ($rules['conditions'] ?? [] as $i => $c) {
            $lines[] = Num::persian((string) ($i + 1)).'. '.(isset($c['conditions']) ? '(گروه)' : CustomerSegments::describe($context->tenant, $c));
        }

        $preview = null;
        if ($refresh && ($rules['conditions'] ?? []) !== []) {
            $preview = CustomerSegments::preview($context->tenant, $rules);
            $s->update(['last_count' => $preview['matching'], 'counted_at' => now()]);
        }

        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('🔄 شمارش و نمونه', callback_data: 'audcount:'.$s->id),
                InlineKeyboardButton::make('➕ شرط', callback_data: 'audadd:'.$s->id),
            )
            ->addRow(
                InlineKeyboardButton::make(($rules['match'] ?? 'all') === 'any' ? '🔀 حالا: هر کدام' : '🔀 حالا: همه با هم', callback_data: 'audmatch:'.$s->id),
                InlineKeyboardButton::make('➖ برداشتن شرط', callback_data: 'audrmlist:'.$s->id),
            )
            ->addRow(
                InlineKeyboardButton::make('✏️ نام', callback_data: 'audren:'.$s->id),
                InlineKeyboardButton::make('📄 کپی', callback_data: 'auddup:'.$s->id),
            )
            ->addRow($s->status === CustomerSegment::ACTIVE
                ? InlineKeyboardButton::make('🗄 بایگانی', callback_data: 'audarc:'.$s->id, style: Ui::DESTRUCTIVE)
                : InlineKeyboardButton::make('♻️ بازگردانی', callback_data: 'audarc:'.$s->id))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'audlist'));

        $body = [
            'شرط‌ها ('.(($rules['match'] ?? 'all') === 'any' ? 'هر کدام برقرار باشد' : 'همه برقرار باشند').'):',
            ...($lines ?: ['— هنوز شرطی ندارد؛ بدون شرط این مخاطب هیچ‌کس را شامل نمی‌شود.']),
            '',
        ];
        if ($preview) {
            $body[] = '📊 مطابق: '.Num::persian(number_format($preview['matching'])).' نفر';
            $body[] = '📨 قابل پیام: '.Num::persian(number_format($preview['reachable']));
            $body[] = '🚫 ربات را بسته‌اند: '.Num::persian(number_format($preview['blocked_the_bot']));
            $sample = CustomerSegments::sample($context->tenant, $rules, 5);
            if ($sample !== []) {
                $body[] = '';
                $body[] = 'نمونه:';
                foreach ($sample as $p) {
                    $body[] = '• '.$p['name'];
                    $pid = (int) $p['id'];
                    $kb->addRow(InlineKeyboardButton::make('❔ چرا '.Ui::label($p['name'], 20), callback_data: "audwhy:{$s->id}:{$pid}"));
                }
            }
        } elseif ($s->counted_at) {
            $body[] = '📊 آخرین شمارش: '.Num::persian(number_format((int) $s->last_count)).' نفر · '.Jalali::dateTime($s->counted_at);
        }

        $this->show($context, Ui::screen('👥 '.$s->name.($s->status === CustomerSegment::ARCHIVED ? ' (بایگانی)' : ''), ...$body), $kb);
    }

    public function why(BotContext $context, int $id, int $userId): void
    {
        if (! $this->requireAdmin($context, 'marketing') || ! ($s = $this->segment($context, $id))) {
            return;
        }
        $user = BotUser::where('tenant_id', $context->tenant->id)->find($userId);
        if (! $user) {
            $context->bot->answerCallbackQuery(text: 'این مشتری پیدا نشد.', show_alert: true);

            return;
        }
        $lines = array_map(fn ($r) => ($r['matches'] ? '✅ ' : '❌ ').$r['condition'], CustomerSegments::explain($context->tenant, (array) $s->rules, $user));
        $context->bot->answerCallbackQuery(text: mb_substr(implode("\n", $lines), 0, 190), show_alert: true);
    }

    // ── create / rename ─────────────────────────────────────────────────────────────────────

    public function askName(BotContext $context, ?int $renameId = null): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $this->ask($context, $context->user(), 'audname:'.($renameId ?? 0), Ui::screen('✏️ نام مخاطب', 'یک نام کوتاه بفرستید، مثلاً «مشتری‌های بدون سرویس فعال»:'), edit: true);
    }

    public function saveName(BotContext $context, BotUser $admin, string $payload, string $text): void
    {
        if (! $this->guards->hasScope($context->tenant, (int) $admin->telegram_id, 'marketing')) {
            return;
        }
        $name = trim($text);
        if (mb_strlen($name) < 2 || mb_strlen($name) > 80) {
            $this->reask($context, $admin, 'audname:'.$payload, '❌ نام باید بین ۲ تا ۸۰ نویسه باشد. دوباره بفرستید:');

            return;
        }
        if ((int) $payload > 0 && ($s = CustomerSegment::where('tenant_id', $context->tenant->id)->find((int) $payload))) {
            $s->update(['name' => $name]);
        } else {
            $s = CustomerSegment::create(['tenant_id' => $context->tenant->id, 'name' => $name, 'rules' => ['match' => 'all', 'conditions' => []], 'created_by' => (int) $admin->telegram_id]);
            AuditLog::record($context->tenant->id, 'audience.created', (int) $admin->telegram_id, $s);
        }
        $context->bot->sendMessage(text: '✅ ذخیره شد. حالا شرط اضافه کنید.', reply_markup: InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('➕ افزودن شرط', callback_data: 'audadd:'.$s->id, style: Ui::PRIMARY))
            ->addRow(InlineKeyboardButton::make('👥 مشاهدهٔ مخاطب', callback_data: 'audv:'.$s->id)));
    }

    // ── add a condition: field → op → value ─────────────────────────────────────────────────

    public function pickField(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing') || ! ($s = $this->segment($context, $id))) {
            return;
        }
        $kb = InlineKeyboardMarkup::make();
        foreach (array_chunk(array_keys(CustomerSegments::FIELDS), 2) as $pair) {
            $kb->addRow(...array_map(fn ($f) => InlineKeyboardButton::make(CustomerSegments::FIELDS[$f][0], callback_data: "audf:{$s->id}:{$f}"), $pair));
        }
        $kb->addRow(InlineKeyboardButton::make('✖️ انصراف', callback_data: 'audv:'.$s->id));
        $this->show($context, Ui::screen('➕ شرط تازه — ۱ از ۳', 'کدام ویژگی مشتری؟'), $kb);
    }

    public function pickOp(BotContext $context, int $id, string $field): void
    {
        if (! $this->requireAdmin($context, 'marketing') || ! ($s = $this->segment($context, $id)) || ! isset(CustomerSegments::FIELDS[$field])) {
            return;
        }
        [$label, $type, $ops] = CustomerSegments::FIELDS[$field];
        if ($type === 'bool') {
            $this->pickValue($context, $id, $field, 'is');

            return;
        }
        $kb = InlineKeyboardMarkup::make()->addRow(...array_map(fn ($op) => InlineKeyboardButton::make(CustomerSegments::OPS[$op], callback_data: "audo:{$s->id}:{$field}:{$op}"), $ops));
        $kb->addRow(InlineKeyboardButton::make('✖️ انصراف', callback_data: 'audv:'.$s->id));
        $this->show($context, Ui::screen('➕ شرط تازه — ۲ از ۳', '«'.$label.'» چطور؟'), $kb);
    }

    public function pickValue(BotContext $context, int $id, string $field, string $op): void
    {
        if (! $this->requireAdmin($context, 'marketing') || ! ($s = $this->segment($context, $id)) || ! isset(CustomerSegments::FIELDS[$field])) {
            return;
        }
        [$label, $type] = CustomerSegments::FIELDS[$field];
        $source = OfferCode::source($context->tenant)->id;
        $choices = match ($type) {
            'bool' => ['1' => 'بله', '0' => 'خیر'],
            'category' => Category::where('tenant_id', $source)->orderBy('sort_order')->limit(30)->pluck('name', 'id')->all(),
            'plan' => Plan::where('tenant_id', $source)->where('is_active', true)->orderBy('category_id')->orderBy('sort_order')->limit(40)->pluck('name', 'id')->all(),
            default => null,
        };

        if ($choices === null) {
            // A number: one typed answer, its own step.
            $admin = $context->user();
            $admin->update(['meta' => array_merge($admin->meta ?? [], [self::WIZARD => ['seg' => $s->id, 'field' => $field, 'op' => $op]])]);
            $this->ask($context, $admin, 'audvalue:'.$s->id, Ui::screen('➕ شرط تازه — ۳ از ۳', '«'.$label.' '.CustomerSegments::OPS[$op].'» چند؟ یک عدد بفرستید:'), edit: true);

            return;
        }
        $kb = InlineKeyboardMarkup::make();
        foreach (array_chunk($choices, 2, true) as $pair) {
            $kb->addRow(...array_map(fn ($k) => InlineKeyboardButton::make(Ui::label((string) $pair[$k], 28), callback_data: "audval:{$s->id}:{$field}:{$op}:{$k}"), array_keys($pair)));
        }
        $kb->addRow(InlineKeyboardButton::make('✖️ انصراف', callback_data: 'audv:'.$s->id));
        $this->show($context, Ui::screen('➕ شرط تازه — ۳ از ۳', '«'.$label.'»: کدام؟'), $kb);
    }

    public function chooseValue(BotContext $context, int $id, string $field, string $op, string $value): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $this->addCondition($context, $id, ['field' => $field, 'op' => $op, 'value' => $value]);
    }

    public function saveValue(BotContext $context, BotUser $admin, string $payload, string $text): void
    {
        if (! $this->guards->hasScope($context->tenant, (int) $admin->telegram_id, 'marketing')) {
            return;
        }
        $w = $admin->meta[self::WIZARD] ?? null;
        if (! is_array($w) || (int) ($w['seg'] ?? 0) !== (int) $payload) {
            return;
        }
        if (Num::intOrNull($text) === null) {
            $this->reask($context, $admin, 'audvalue:'.$payload, '❌ یک عدد بفرستید:');

            return;
        }
        $admin->update(['meta' => array_diff_key($admin->meta ?? [], [self::WIZARD => 1])]);
        $this->addCondition($context, (int) $payload, ['field' => $w['field'], 'op' => $w['op'], 'value' => Num::intOrNull($text)], fresh: true);
    }

    private function addCondition(BotContext $context, int $id, array $condition, bool $fresh = false): void
    {
        if (! ($s = $this->segment($context, $id))) {
            return;
        }
        $rules = (array) $s->rules;
        $rules['conditions'][] = $condition;
        [$clean, $errors] = CustomerSegments::validate($context->tenant, $rules);
        if ($clean === null) {
            $msg = '❌ '.implode("\n", $errors);
            $fresh ? $context->bot->sendMessage(text: $msg, reply_markup: $this->backTo('audv:'.$id, '🔙 بازگشت')) : $context->bot->answerCallbackQuery(text: mb_substr($msg, 0, 190), show_alert: true);

            return;
        }
        $s->update(['rules' => $clean, 'last_count' => null, 'counted_at' => null]);
        AuditLog::record($context->tenant->id, 'audience.changed', (int) $context->user()->telegram_id, $s, ['added' => $condition]);
        if ($fresh) {
            $context->bot->sendMessage(text: '✅ شرط اضافه شد.', reply_markup: $this->backTo('audv:'.$id, '👥 مشاهدهٔ مخاطب'));

            return;
        }
        $context->bot->answerCallbackQuery(text: 'شرط اضافه شد ✅');
        $this->view($context, $id);
    }

    // ── remove, match, duplicate, archive ───────────────────────────────────────────────────

    public function removeList(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing') || ! ($s = $this->segment($context, $id))) {
            return;
        }
        $kb = InlineKeyboardMarkup::make();
        foreach (($s->rules['conditions'] ?? []) as $i => $c) {
            $kb->addRow(InlineKeyboardButton::make('➖ '.Ui::label(isset($c['conditions']) ? '(گروه)' : CustomerSegments::describe($context->tenant, $c), 40), callback_data: "audrmq:{$s->id}:{$i}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'audv:'.$s->id));
        $this->show($context, Ui::screen('➖ برداشتن شرط', 'کدام شرط برداشته شود؟'), $kb);
    }

    /** One more tap before a condition goes: the audience a campaign uses changes with it. */
    public function confirmRemove(BotContext $context, int $id, int $index): void
    {
        if (! $this->requireAdmin($context, 'marketing') || ! ($s = $this->segment($context, $id))) {
            return;
        }
        $c = $s->rules['conditions'][$index] ?? null;
        if ($c === null) {
            $this->view($context, $id);

            return;
        }
        $this->show($context, Ui::screen('❓ برداشتن شرط',
            '«'.(isset($c['conditions']) ? '(گروه)' : CustomerSegments::describe($context->tenant, $c)).'»',
            '',
            'هر ارسالی که از این مخاطب استفاده می‌کند از همین لحظه با شرط‌های تازه حساب می‌شود.',
        ), InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make('✅ بله، برداشته شود', callback_data: "audrm:{$s->id}:{$index}", style: Ui::DESTRUCTIVE),
            InlineKeyboardButton::make('✖️ نه', callback_data: 'audv:'.$s->id),
        ));
    }

    public function remove(BotContext $context, int $id, int $index): void
    {
        if (! $this->requireAdmin($context, 'marketing') || ! ($s = $this->segment($context, $id))) {
            return;
        }
        $rules = (array) $s->rules;
        if (isset($rules['conditions'][$index])) {
            array_splice($rules['conditions'], $index, 1);
            $s->update(['rules' => $rules, 'last_count' => null, 'counted_at' => null]);
            AuditLog::record($context->tenant->id, 'audience.changed', (int) $context->user()->telegram_id, $s, ['removed' => $index]);
        }
        $context->bot->answerCallbackQuery(text: 'حذف شد');
        $this->view($context, $id);
    }

    public function toggleMatch(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing') || ! ($s = $this->segment($context, $id))) {
            return;
        }
        $rules = (array) $s->rules;
        $rules['match'] = ($rules['match'] ?? 'all') === 'any' ? 'all' : 'any';
        $s->update(['rules' => $rules, 'last_count' => null, 'counted_at' => null]);
        $this->view($context, $id);
    }

    public function duplicate(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing') || ! ($s = $this->segment($context, $id))) {
            return;
        }
        $copy = CustomerSegment::create(['tenant_id' => $s->tenant_id, 'name' => mb_substr($s->name.' (کپی)', 0, 80), 'rules' => $s->rules, 'created_by' => (int) $context->user()->telegram_id]);
        AuditLog::record($context->tenant->id, 'audience.duplicated', (int) $context->user()->telegram_id, $copy, ['from' => $s->id]);
        $context->bot->answerCallbackQuery(text: 'کپی ساخته شد ✅');
        $this->view($context, $copy->id);
    }

    public function toggleArchive(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing') || ! ($s = $this->segment($context, $id))) {
            return;
        }
        $to = $s->status === CustomerSegment::ACTIVE ? CustomerSegment::ARCHIVED : CustomerSegment::ACTIVE;
        $s->update(['status' => $to]);
        AuditLog::record($context->tenant->id, 'audience.'.($to === CustomerSegment::ARCHIVED ? 'archived' : 'restored'), (int) $context->user()->telegram_id, $s);
        $context->bot->answerCallbackQuery(text: $to === CustomerSegment::ARCHIVED ? 'بایگانی شد؛ ارسال‌های زمان‌بندی‌شده به آن به هیچ‌کس نمی‌رسد.' : 'بازگردانده شد ✅', show_alert: $to === CustomerSegment::ARCHIVED);
        $this->view($context, $id);
    }

    private function segment(BotContext $context, int $id): ?CustomerSegment
    {
        $s = CustomerSegment::where('tenant_id', $context->tenant->id)->find($id);
        if (! $s) {
            $context->bot->answerCallbackQuery(text: 'این مخاطب پیدا نشد.', show_alert: true);
        }

        return $s;
    }

    private function show(BotContext $context, string $text, InlineKeyboardMarkup $kb): void
    {
        try {
            $context->bot->editMessageText(text: $text, reply_markup: $kb);
        } catch (\Throwable) {
            $context->bot->sendMessage(text: $text, reply_markup: $kb);
        }
        if ($context->bot->callbackQuery() !== null) {
            try {
                $context->bot->answerCallbackQuery();
            } catch (\Throwable) {
                // already answered
            }
        }
    }
}
