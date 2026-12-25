<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\UserGroup;
use App\Support\Num;
use App\Support\PaymentKeyboard;
use App\Support\PaymentRails;
use App\Support\RailLimits;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «📏 حداقل و حداکثر مبلغ» — the range of amounts each payment rail accepts, for everybody and per
 * customer group (see Support\RailLimits for the stored shape and the rules).
 *
 * list of rails → one rail (the default rule + the group overrides) → a two-step wizard, min then max,
 * each skippable with «بدون محدودیت» and cancelable; ✏️ / 🗑 (with a confirm) on every row.
 *
 * The armed step carries what it is for — `rlimmin:card:*` / `rlimmax:card:12` (rail, then `*` for the
 * default or a group id) — so the wizard bag `meta['rlim_wizard']` holds only the one typed answer
 * (the min) and a cancel is not nagged about «answers at risk».
 */
final class RailLimitsScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $tenant = $context->tenant;

        $kb = new InlineKeyboardMarkup;
        foreach (RailLimits::rails() as $rail) {
            $default = RailLimits::stored($tenant, $rail, RailLimits::DEFAULT);
            $groups = count(RailLimits::overrides($tenant, $rail));
            if ($default === null && $groups === 0 && ! PaymentRails::live($tenant, $rail)) {
                continue; // nothing to limit until customers can pay by it
            }
            $mark = ($default !== null || $groups > 0) ? '📏' : '▫️';
            $kb->addRow(new InlineKeyboardButton(
                $mark.' '.(PaymentKeyboard::RAIL_LABELS[$rail] ?? $rail).($groups > 0 ? ' · '.Num::persian((string) $groups).' گروه' : ''),
                callback_data: "rlimview:{$rail}",
            ));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:payrules'));

        $context->bot->editMessageText(
            text: Ui::screen('📏 حداقل و حداکثر مبلغ',
                'برای هر روش پرداخت می‌توانید کمترین و بیشترین مبلغ (تومان) را تعیین کنید؛ برای همهٔ مشتری‌ها، یا جداگانه برای هر گروه کاربری.',
                '',
                'مبلغ خارج از بازه روی فاکتور با دلیلش غیرفعال نشان داده می‌شود و دکمهٔ قدیمی هم کار نمی‌کند. روی شارژ کیف پول هم اعمال می‌شود.',
                'کف خود درگاه‌ها (هوش‌پی و تون‌پی) را نمی‌توان پایین‌تر آورد.',
                '',
                '📏 = محدودیت دارد · ▫️ = بدون محدودیت',
                'روش خاموش یا تنظیم‌نشده اینجا نیست؛ با راه افتادنش به فهرست اضافه می‌شود.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function view(BotContext $context, string $rail, ?string $notice = null): void
    {
        if (! $this->requireOwner($context, 'finance') || ! $this->railOk($context, $rail)) {
            return;
        }
        $tenant = $context->tenant;
        $names = UserGroup::where('tenant_id', $tenant->id)->pluck('name', 'id');

        $default = RailLimits::stored($tenant, $rail, RailLimits::DEFAULT);
        $kb = new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton(
            '✏️ پیش‌فرض (همه): '.($default ? RailLimits::describe($default['min'], $default['max']) : 'بدون محدودیت'),
            callback_data: "rlimset:{$rail}:*",
        ));
        if ($default !== null) {
            $kb->addRow(new InlineKeyboardButton('🗑 برداشتن محدودیت پیش‌فرض', callback_data: "rlimdelask:{$rail}:*"));
        }

        $lines = [];
        foreach (RailLimits::overrides($tenant, $rail) as $gid => $rule) {
            $name = $names[$gid] ?? 'گروه حذف‌شده';
            $lines[] = '👥 '.e($name).' — '.RailLimits::describe($rule['min'], $rule['max']);
            $kb->addRow(
                new InlineKeyboardButton('✏️ '.Ui::clip($name, 24), callback_data: "rlimset:{$rail}:{$gid}"),
                new InlineKeyboardButton('🗑', callback_data: "rlimdelask:{$rail}:{$gid}"),
            );
        }
        $kb->addRow(new InlineKeyboardButton('➕ قانون برای یک گروه', callback_data: "rlimadd:{$rail}", style: Ui::PRIMARY));
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:raillimits'));

        $floor = RailLimits::hardMin($rail);
        $context->bot->editMessageText(
            text: Ui::screen('📏 '.(PaymentKeyboard::RAIL_LABELS[$rail] ?? $rail),
                ...array_values(array_filter([
                    $notice,
                    $notice !== null ? '' : null,
                    Ui::field('🌐', 'پیش‌فرض (همه)', $default ? RailLimits::describe($default['min'], $default['max']) : 'بدون محدودیت'),
                    $floor > 0 ? Ui::field('🔒', 'کف خود درگاه', Num::persian(number_format($floor)).' تومان') : null,
                    '',
                    $lines === [] ? 'قانون گروهی ثبت نشده؛ همه از پیش‌فرض پیروی می‌کنند.' : '👥 قانون گروه‌ها:',
                    ...$lines,
                    '',
                    'قانون یک گروه جایگزین کامل پیش‌فرض برای اعضای همان گروه می‌شود؛ مشتری بدون گروه از پیش‌فرض پیروی می‌کند.',
                ], fn ($l) => $l !== null)),
            ),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /** ➕ — pick the group first (groups without a rule yet). */
    public function addGroup(BotContext $context, string $rail): void
    {
        if (! $this->requireOwner($context, 'finance') || ! $this->railOk($context, $rail)) {
            return;
        }
        $taken = array_keys(RailLimits::overrides($context->tenant, $rail));
        $groups = UserGroup::where('tenant_id', $context->tenant->id)->whereNotIn('id', $taken)->orderBy('name')->take(30)->get();

        $kb = new InlineKeyboardMarkup;
        foreach ($groups as $group) {
            $kb->addRow(new InlineKeyboardButton('👥 '.Ui::clip($group->name, 40), callback_data: "rlimset:{$rail}:{$group->id}"));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "rlimview:{$rail}"));

        $context->bot->editMessageText(
            text: $groups->isEmpty()
                ? Ui::screen('➕ قانون برای یک گروه', 'گروه کاربری بدون قانون نمانده است؛ اول از بخش گروه‌های کاربری یک گروه بسازید.')
                : Ui::screen('➕ قانون برای یک گروه (۱ از ۳)', 'کدام گروه کاربری؟'),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Entry of the wizard for the default (`*`) or one group — new or edit. */
    public function start(BotContext $context, string $rail, string $key): void
    {
        if (! $this->requireOwner($context, 'finance') || ! $this->railOk($context, $rail) || ! $this->keyOk($context, $key)) {
            return;
        }
        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => "rlimmin:{$rail}:{$key}", 'rlim_wizard' => []])]);

        $current = RailLimits::stored($context->tenant, $rail, $key);
        $context->bot->editMessageText(
            text: Ui::screen('📏 '.$this->subject($context, $rail, $key).' (۱ از ۲)',
                ...array_values(array_filter([
                    $current ? Ui::field('📌', 'مقدار فعلی', RailLimits::describe($current['min'], $current['max'])) : null,
                    'حداقل مبلغ را به تومان بفرستید؛ مثلاً 50000.',
                    'اگر حداقل ندارد، «بدون محدودیت» را بزنید.',
                ])),
            ),
            reply_markup: $this->withSkip('rlimskipmin'),
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter `rlimmin` (KEYED: the part of `awaiting` after the first colon, `card:*`). */
    public function min(BotContext $context, BotUser $admin, string $target, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, 'finance')) {
            return;
        }
        $value = Num::intOrNull($text);
        if ($value === null || $value < 0) {
            $this->again($context, $admin, "rlimmin:{$target}", 'rlimskipmin', '❌ حداقل را به تومان و فقط با عدد بفرستید، یا «بدون محدودیت» را بزنید:');

            return;
        }
        $this->toMax($context, $admin, $target, $value, false);
    }

    public function skipMin(BotContext $context): void
    {
        $admin = $context->user();
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        if (! str_starts_with((string) ($admin->meta['awaiting'] ?? ''), 'rlimmin:')) {
            $context->bot->answerCallbackQuery(text: 'این مرحله دیگر فعال نیست.', show_alert: true);

            return;
        }
        $this->toMax($context, $admin, $this->armedTarget($admin), 0, true);
    }

    private function toMax(BotContext $context, BotUser $admin, string $target, int $min, bool $edit): void
    {
        [$rail, $key] = $this->target($target);
        if ($rail === null) {
            $this->torn($context, $admin, $edit);

            return;
        }
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => "rlimmax:{$rail}:{$key}", 'rlim_wizard' => ['min' => $min]])]);

        $args = [
            'text' => Ui::screen('📏 '.$this->subject($context, $rail, $key).' (۲ از ۲)',
                Ui::field('⬇️', 'حداقل', $min > 0 ? Num::persian(number_format($min)).' تومان' : 'بدون محدودیت'),
                '',
                'حداکثر مبلغ را به تومان بفرستید؛ مثلاً 2000000.',
                'اگر سقف ندارد، «بدون محدودیت» را بزنید.',
            ),
            'reply_markup' => $this->withSkip('rlimskipmax'),
            'parse_mode' => 'HTML',
        ];
        if ($edit) {
            $context->bot->editMessageText(...$args);
            $context->bot->answerCallbackQuery();
        } else {
            $context->bot->sendMessage(...$args);
        }
    }

    /** TextRouter `rlimmax` (KEYED). */
    public function max(BotContext $context, BotUser $admin, string $target, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, 'finance')) {
            return;
        }
        $value = Num::intOrNull($text);
        if ($value === null || $value < 0) {
            $this->again($context, $admin, "rlimmax:{$target}", 'rlimskipmax', '❌ حداکثر را به تومان و فقط با عدد بفرستید، یا «بدون محدودیت» را بزنید:');

            return;
        }
        $this->finish($context, $admin, $target, $value, false);
    }

    public function skipMax(BotContext $context): void
    {
        $admin = $context->user();
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        if (! str_starts_with((string) ($admin->meta['awaiting'] ?? ''), 'rlimmax:')) {
            $context->bot->answerCallbackQuery(text: 'این مرحله دیگر فعال نیست.', show_alert: true);

            return;
        }
        $this->finish($context, $admin, $this->armedTarget($admin), 0, true);
    }

    private function finish(BotContext $context, BotUser $admin, string $target, int $max, bool $edit): void
    {
        [$rail, $key] = $this->target($target);
        $bag = $admin->meta['rlim_wizard'] ?? [];
        if ($rail === null || ! isset($bag['min'])) {
            $this->torn($context, $admin, $edit);

            return;
        }
        $min = (int) $bag['min'];
        if ($min > 0 && $max > 0 && $max < $min) {
            // Stays on the max step; the min they typed is kept. (Only a typed max can get here:
            // «بدون محدودیت» is 0.)
            $this->again($context, $admin, "rlimmax:{$target}", 'rlimskipmax',
                '❌ حداکثر نباید از حداقل ('.Num::persian(number_format($min)).' تومان) کمتر باشد. دوباره بفرستید یا «بدون محدودیت» را بزنید:');

            return;
        }
        if (! RailLimits::set($context->tenant, $rail, $key, $min, $max)) {
            $this->torn($context, $admin, $edit);

            return;
        }
        $context->tenant->refresh();
        $this->clear($admin);
        AuditLog::record($context->tenant->id, 'payment.rail_limits', (int) $admin->telegram_id, $context->tenant, [
            'rail' => $rail, 'key' => $key, 'min' => $min, 'max' => $max,
        ]);

        $args = [
            'text' => Ui::screen('✅ ذخیره شد',
                Ui::field('📏', $this->subject($context, $rail, $key), RailLimits::describe($min, $max)),
            ),
            'reply_markup' => $this->backTo("rlimview:{$rail}", '🔙 بازگشت'),
            'parse_mode' => 'HTML',
        ];
        if ($edit) {
            $context->bot->editMessageText(...$args);
            $context->bot->answerCallbackQuery();
        } else {
            $context->bot->sendMessage(...$args);
        }
    }

    public function deleteAsk(BotContext $context, string $rail, string $key): void
    {
        if (! $this->requireOwner($context, 'finance') || ! $this->railOk($context, $rail)) {
            return;
        }
        $rule = RailLimits::stored($context->tenant, $rail, $key);
        if ($rule === null) {
            $this->view($context, $rail);

            return;
        }
        $context->bot->editMessageText(
            text: Ui::screen('🗑 حذف قانون',
                Ui::field('📏', $this->subject($context, $rail, $key), RailLimits::describe($rule['min'], $rule['max'])),
                '',
                $key === RailLimits::DEFAULT
                    ? 'محدودیت پیش‌فرض برداشته می‌شود و این روش برای همه بدون محدودیت می‌شود (به‌جز کف خود درگاه).'
                    : 'اعضای این گروه به قانون پیش‌فرض برمی‌گردند.',
            ),
            reply_markup: new InlineKeyboardMarkup()
                ->addRow(new InlineKeyboardButton('✅ بله، حذف کن', callback_data: "rlimdelok:{$rail}:{$key}", style: Ui::DESTRUCTIVE))
                ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "rlimview:{$rail}")),
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, string $rail, string $key): void
    {
        if (! $this->requireOwner($context, 'finance') || ! $this->railOk($context, $rail)) {
            return;
        }
        if ($key === RailLimits::DEFAULT) {
            RailLimits::set($context->tenant, $rail, RailLimits::DEFAULT, 0, 0);
        } else {
            RailLimits::forget($context->tenant, $rail, $key);
        }
        $context->tenant->refresh();
        AuditLog::record($context->tenant->id, 'payment.rail_limits_removed', $context->telegramId(), $context->tenant, ['rail' => $rail, 'key' => $key]);
        $this->view($context, $rail, '✅ قانون حذف شد.');
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** @return array{0:?string,1:?string} the rail and key a step belongs to, from `card:*` */
    private function target(string $target): array
    {
        $parts = explode(':', $target, 2);
        if (count($parts) !== 2 || ! $this->railKnown($parts[0]) || ($parts[1] !== RailLimits::DEFAULT && ! ctype_digit($parts[1]))) {
            return [null, null];
        }

        return [$parts[0], $parts[1]];
    }

    /** `card:*` out of the armed `rlimmin:card:*` — a button step reads it here; a typed one is handed it. */
    private function armedTarget(BotUser $admin): string
    {
        return explode(':', (string) ($admin->meta['awaiting'] ?? ''), 2)[1] ?? '';
    }

    private function railKnown(mixed $rail): bool
    {
        return is_string($rail) && in_array($rail, RailLimits::rails(), true);
    }

    private function railOk(BotContext $context, string $rail): bool
    {
        if ($this->railKnown($rail)) {
            return true;
        }
        $context->bot->answerCallbackQuery(text: 'روش نامعتبر است.', show_alert: true);

        return false;
    }

    /** The default, or a group of THIS shop. */
    private function keyOk(BotContext $context, string $key): bool
    {
        if ($key === RailLimits::DEFAULT
            || (ctype_digit($key) && UserGroup::where('tenant_id', $context->tenant->id)->whereKey((int) $key)->exists())) {
            return true;
        }
        $context->bot->answerCallbackQuery(text: 'این گروه پیدا نشد.', show_alert: true);

        return false;
    }

    private function subject(BotContext $context, string $rail, string $key): string
    {
        $name = PaymentKeyboard::RAIL_LABELS[$rail] ?? $rail;
        if ($key === RailLimits::DEFAULT) {
            return $name.' · همه';
        }
        $group = UserGroup::where('tenant_id', $context->tenant->id)->whereKey((int) $key)->value('name');

        return $name.' · '.e((string) ($group ?? 'گروه'));
    }

    /** A retry prompt: the step is picked back up, and the skip + cancel controls are on it. */
    private function again(BotContext $context, BotUser $admin, string $state, string $skip, string $message): void
    {
        // The router put the step down to read this answer; a wrong one picks it back up.
        $this->wizard->arm($admin, $state);
        $context->bot->sendMessage(text: $message, reply_markup: $this->withSkip($skip));
    }

    private function withSkip(string $callback): InlineKeyboardMarkup
    {
        $kb = new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton('♾ بدون محدودیت', callback_data: $callback));
        foreach ($this->cancelRow(false)->inline_keyboard as $row) {
            $kb->addRow(...$row);
        }

        return $kb;
    }

    private function clear(BotUser $admin): void
    {
        $meta = $admin->meta ?? [];
        unset($meta['awaiting'], $meta['awaiting_at'], $meta['rlim_wizard']);
        $admin->update(['meta' => $meta]);
    }

    private function torn(BotContext $context, BotUser $admin, bool $edit): void
    {
        $this->clear($admin);
        $message = 'این فرم نیمه‌کاره مانده بود؛ دوباره از اول شروع کنید.';
        if ($edit) {
            $context->bot->answerCallbackQuery(text: $message, show_alert: true);
        } else {
            $context->bot->sendMessage(text: $message, reply_markup: $this->backTo('admin:raillimits', '🔙 بازگشت'));
        }
    }
}
